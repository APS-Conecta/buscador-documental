# SPDX-License-Identifier: AGPL-3.0-or-later
"""Per-page OCR policy (ADR-0012). Runs inside the parser container only.

Each PDF page is classified from its own text layer:
  native      plausible text: kept as is (source "layer", no confidence). A numeric-heavy table counts as plausible
              when its non-letters are digits, not symbols (issue 17)
  image-only  no usable text: OCR (ocrmypdf --skip-text) (source "ocr")
  untrusted   text that fails the plausibility tests, or any text on a page with a scan-sized image: OCR with
              --force-ocr, the layer is thrown away
OCR runs on one-page PDFs, so a timeout or failure is attributed to a page and nothing depends on how ocrmypdf lays out
its sidecar for a whole document. Confidence is the mean Tesseract word confidence (0-100) of the OCR'd page.
A page carrying a scan-sized image is always OCR'd, whatever its text layer says. Known limit: a born-digital page whose
layer is wrong but has no large image passes if the layer looks like prose or a valid table."""
import csv
import hashlib
import io
import os
import re
import subprocess
import tempfile
from functools import lru_cache

LANGS = os.environ.get("BD_OCR_LANGS", "spa+eng")
POLICY = "perpage-4"
ROTATE_THRESHOLD = "2.0"       # ocrmypdf default 14 ignores sparse pages (OSD confidence ~4.5 on a four-line page)
PAGE_TIMEOUT = int(os.environ.get("BD_PAGE_TIMEOUT", "300"))
OCR_PAGE_SECONDS = 13         # perpage-2 cost of one OCR'd page, confidence pass included (capacity-sheet.md, S2 additions)
MIN_CHARS = 5
MAX_BAD_SHARE = 0.02          # U+FFFD, private-use and control characters
MIN_LETTER_SHARE = 0.5
MIN_ALNUM_SHARE = 0.6         # under this share of digits+letters a numeric-heavy page is symbol noise, not a table
SCAN_PIXELS = 1_000_000       # an image this large on a page makes the page a scan: its text layer is not trusted
STOPWORD_CHECK_FROM = 30      # letters; shorter snippets ("Página 3 de 10") are not judged by vocabulary

STOPWORDS = set("""
de la el en y a los que del las por con una para es se un al lo como mas o su no sus este esta son pero ha fue si
ya entre sobre sin desde muy hay cada tambien segun ser han tiene hasta donde cuando nos le les me mi te tu
the of and to in is that for it with as was on are by this be or from at have an not but they his her their which
will would can has had were been one all there when what so if out about into than them these those
""".split())


def classify(text: str, image_heavy: bool = False) -> str:
    """image_heavy: the page carries a scan-sized image. Whatever text rides on top of a scan cannot be checked without
    reading the image, which costs as much as OCR, so such a page is always OCR'd (S2 evaluation: a short layer of wrong
    words passes every text-only test)."""
    chars = [c for c in text if not c.isspace()]
    if not chars:
        return "image-only"
    if len(chars) < MIN_CHARS:
        return "untrusted"            # a bare page number is indistinguishable from debris, and --skip-text would keep it
    if image_heavy:
        return "untrusted"
    bad = sum(1 for c in chars if c == "�" or 0xE000 <= ord(c) <= 0xF8FF or (ord(c) < 32) or 0x7F <= ord(c) < 0xA0)
    letters = sum(1 for c in chars if c.isalpha())
    # a numeric-heavy table holds few letters: it fails the letter share only because its non-letters are digits,
    # which is tabular content, not the symbol noise the share test guards against (issue 17)
    alnum = sum(1 for c in chars if c.isalnum())
    if bad / len(chars) > MAX_BAD_SHARE or (letters / len(chars) < MIN_LETTER_SHARE
                                            and alnum / len(chars) < MIN_ALNUM_SHARE):
        return "untrusted"
    if letters >= STOPWORD_CHECK_FROM:
        words = re.findall(r"[^\W\d_]+", text.lower())
        hits = sum(1 for w in words if _fold(w) in STOPWORDS)
        if hits == 0:
            return "untrusted"
    return "native"


def _fold(w: str) -> str:
    import unicodedata
    return "".join(c for c in unicodedata.normalize("NFD", w) if not unicodedata.combining(c))


def _ocr_args(image: bool = False) -> list:
    """The output-affecting ocrmypdf arguments: one definition for _ocr_page_once (which runs them) and version()
    (which digests them), so the command and ocr_ver cannot drift (issue 101). Built at call time from the module
    constants, so a changed threshold moves both the command and the digest with no edit here; the raster input's
    assumed DPI changes the OCR text, so the image flag is policy too."""
    args = ["--deskew", "--rotate-pages", "--rotate-pages-threshold", ROTATE_THRESHOLD, "-l", LANGS,
            "--output-type", "pdf", "--optimize", "0"]
    if image:
        args += ["--image-dpi", "300"]
    return args


# The confidence pass's output-affecting arguments (page_confidence): the rasterisation and the TSV call decide
# ocr_conf, so version() digests them too (issue 101).
RASTER_ARGS = ("-q", "-dSAFER", "-dBATCH", "-dNOPAUSE", "-dFirstPage=1", "-dLastPage=1", "-sDEVICE=pnggray", "-r200")
TSV_ARGS = ("-l", LANGS, "tsv")


class OcrFailed(Exception):
    pass


class OcrTimeout(Exception):
    pass


@lru_cache(maxsize=1)
def _tool_versions() -> str:
    """ocrmypdf and tesseract versions with the languages, recorded in every result's ocr_ver."""
    def first(cmd):
        r = subprocess.run(cmd, capture_output=True, text=True)
        return (r.stdout or r.stderr).strip().splitlines()[0] if (r.stdout or r.stderr) else "unknown"
    return f"ocrmypdf {first(['ocrmypdf', '--version'])}; {first(['tesseract', '--version'])}; langs={LANGS}"


@lru_cache(maxsize=1)
def version() -> str:
    """Tool versions plus the policy name and a digest of the policy's settings, so any threshold or flag change
    alters ocr_ver with no manual POLICY bump (ADR-0012 decision 4). PAGE_TIMEOUT and --jobs are resource limits,
    not policy: they stay out, so deployments with different limits share one ocr_ver."""
    settings = (MIN_CHARS, MAX_BAD_SHARE, MIN_LETTER_SHARE, MIN_ALNUM_SHARE, SCAN_PIXELS, STOPWORD_CHECK_FROM,
                sorted(STOPWORDS), _ocr_args(), _ocr_args(image=True), RASTER_ARGS, TSV_ARGS)
    return f"{_tool_versions()}; policy={POLICY}; flags={hashlib.sha256(repr(settings).encode()).hexdigest()}"


SKIP_MARKER = "[OCR skipped"


def ocr_page(src: str, force: bool, workdir: str, image: bool = False) -> tuple:
    """OCRs a one-page PDF (or an image). Returns (text, output_pdf). If ocrmypdf declined the page (it writes a marker
    instead of text), the page is read again with --force-ocr: the marker is never stored as content."""
    text, out = _ocr_page_once(src, force, workdir, image)
    if text.startswith(SKIP_MARKER) or text.startswith("[skipped page]"):
        if force:
            return "", out
        text, out = _ocr_page_once(src, True, workdir, image)
        if text.startswith(SKIP_MARKER) or text.startswith("[skipped page]"):
            return "", out
    return text, out


def _ocr_page_once(src: str, force: bool, workdir: str, image: bool = False) -> tuple:
    sidecar = os.path.join(workdir, "side.txt")
    out_pdf = os.path.join(workdir, "out.pdf")
    cmd = ["ocrmypdf", "--sidecar", sidecar, "--force-ocr" if force else "--skip-text", *_ocr_args(image),
           # resource limits, not policy: a deployment's PAGE_TIMEOUT must not change ocr_ver (issue 101)
           "--jobs", "1",
           # tesseract's own limit makes ocrmypdf exit 0 with a blank page, so it must never fire before this call's timeout
           "--tesseract-timeout", str(PAGE_TIMEOUT), "-q"]
    try:
        r = subprocess.run(cmd + [src, out_pdf], capture_output=True, text=True, timeout=PAGE_TIMEOUT)
    except subprocess.TimeoutExpired as e:
        raise OcrTimeout() from e
    if r.returncode != 0:
        raise OcrFailed(f"ocrmypdf exit {r.returncode}")       # not its stderr: that can hold page text
    with open(sidecar, encoding="utf-8", errors="replace") as fh:
        text = fh.read().replace("\f", "").strip()
    return text, out_pdf


def page_confidence(pdf: str, workdir: str) -> float:
    """Mean Tesseract word confidence over the rasterised first page of `pdf`."""
    png = os.path.join(workdir, "page.png")
    try:
        r = subprocess.run(["gs", *RASTER_ARGS, f"-sOutputFile={png}", pdf], capture_output=True, timeout=PAGE_TIMEOUT)
    except subprocess.TimeoutExpired as e:
        raise OcrTimeout() from e
    if r.returncode != 0 or not os.path.exists(png):
        raise OcrFailed("rasterising for confidence failed")
    try:
        t = subprocess.run(["tesseract", png, "stdout", *TSV_ARGS], capture_output=True, text=True,
                           timeout=PAGE_TIMEOUT)
    except subprocess.TimeoutExpired as e:
        raise OcrTimeout() from e
    if t.returncode != 0:
        raise OcrFailed("tesseract tsv failed")
    confs = []
    for row in csv.DictReader(io.StringIO(t.stdout), delimiter="\t", quoting=csv.QUOTE_NONE):
        try:
            if int(row["level"]) == 5 and float(row["conf"]) >= 0 and (row.get("text") or "").strip():
                confs.append(float(row["conf"]))
        except (ValueError, KeyError, TypeError):
            continue
    return round(sum(confs) / len(confs), 1) if confs else 0.0


def _layer_texts(path: str) -> list:
    import extract
    return extract.extract(path)


def _image_heavy(pdf) -> list:
    """Per-page scan flag for an open pikepdf document."""
    import extract
    return [any(w * h >= SCAN_PIXELS for w, h in extract.page_images(page)) for page in pdf.pages]


def _single_page(pdf, index: int, dst: str) -> None:
    """Writes page `index` of the already-open `pdf` to a one-page PDF at `dst`."""
    import pikepdf
    with pikepdf.new() as one:
        one.pages.append(pdf.pages[index])
        one.save(dst)


def _is_image(path: str) -> bool:
    with open(path, "rb") as fh:
        return fh.read(4).startswith((b"\x89PNG", b"\xff\xd8\xff", b"II*\x00", b"MM\x00*"))


def run(path: str, layer: list = None, announce=None) -> dict:
    """Returns {"pages": [...], "conf": [... or None], "source": ["layer"|"ocr", ...]}. `announce`, if given, receives
    once, before the first OCR, the extra seconds the OCR'd pages need."""
    import pikepdf
    pages, conf, source = [], [], []
    with tempfile.TemporaryDirectory() as tmp:
        if _is_image(path):
            text, out = ocr_page(path, False, tmp, image=True)
            return {"pages": [text], "conf": [page_confidence(out, tmp)], "source": ["ocr"]}
        layer = layer if layer is not None else _layer_texts(path)
        with pikepdf.open(path) as pdf:         # one parse for the whole run: scan flags below, page extraction in the loop
            import extract
            extract.require_page_aligned(layer, len(pdf.pages))   # issue 100: never zip a short layer or index past the end
            heavy = _image_heavy(pdf)
            kinds = [classify(t, h) for t, h in zip(layer, heavy)]
            if announce is not None:
                announce(OCR_PAGE_SECONDS * sum(k != "native" for k in kinds))
            for i, (text, kind) in enumerate(zip(layer, kinds)):
                if kind == "native":
                    pages.append(text)
                    conf.append(None)
                    source.append("layer")
                    continue
                with tempfile.TemporaryDirectory(dir=tmp) as work:  # scratch holds one page at a time
                    one = os.path.join(work, "in.pdf")
                    _single_page(pdf, i, one)
                    ocr_text, out = ocr_page(one, force=(kind == "untrusted"), workdir=work)
                    pages.append(ocr_text)
                    conf.append(page_confidence(out, work))
                    source.append("ocr")
    return {"pages": pages, "conf": conf, "source": source}
