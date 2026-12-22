# SPDX-License-Identifier: AGPL-3.0-or-later
"""Per-page OCR policy (ADR-0012). Runs inside the parser container only.

Each PDF page is classified from its own text layer:
  native      plausible text: kept as is (source "layer", no confidence). A numeric-heavy table counts as plausible
              when its non-letters are digits, not symbols (issue 17)
  image-only  no usable text: OCR (source "ocr")
  untrusted   text that fails the plausibility tests, or any text on a page with a scan-sized image: OCR, the layer is
              thrown away
Each OCR'd page or image is rasterised once in memory (pdftoppm, 300 DPI greyscale) and read by one tesseract call
(stdin to TSV), so a timeout or failure is attributed to a page. Text and confidence both come from that TSV: confidence
is the mean Tesseract word confidence (0-100) of the OCR'd page.
A page carrying a scan-sized image is always OCR'd, whatever its text layer says. Known limit: a born-digital page whose
layer is wrong but has no large image passes if the layer looks like prose or a valid table."""
import csv
import hashlib
import io
import os
import re
import subprocess
from functools import lru_cache

LANGS = os.environ.get("BD_OCR_LANGS", "spa+eng")
POLICY = "perpage-5"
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


# The one rasterisation and the one tesseract call decide the text and ocr_conf, so version() digests their arguments
# (issue 101). Page numbers and the file are not policy.
RASTER_ARGS = ("-r", "300", "-gray", "-singlefile")   # PGM: no PNG compression, which costs more than the OCR itself
MAX_EDGE = 5000                # px: a page or image is scaled down to this longest edge before OCR
# page segmentation with orientation detection (rotated scans), no automatic inversion pass (it doubles the time on dark headers)
TSV_ARGS = ("-l", LANGS, "--dpi", "300", "--psm", "1", "-c", "tessedit_do_invert=0", "tsv")


class OcrFailed(Exception):
    pass


class OcrTimeout(Exception):
    pass


@lru_cache(maxsize=1)
def _tool_versions() -> str:
    """pdftoppm and tesseract versions with the languages, recorded in every result's ocr_ver."""
    def first(cmd):
        r = subprocess.run(cmd, capture_output=True, text=True)
        return (r.stdout or r.stderr).strip().splitlines()[0] if (r.stdout or r.stderr) else "unknown"
    return f"pdftoppm {first(['pdftoppm', '-v'])}; {first(['tesseract', '--version'])}; langs={LANGS}"


@lru_cache(maxsize=1)
def version() -> str:
    """Tool versions plus the policy name and a digest of the policy's settings, so any threshold or flag change
    alters ocr_ver with no manual POLICY bump (ADR-0012 decision 4). PAGE_TIMEOUT is a resource limit,
    not policy: they stay out, so deployments with different limits share one ocr_ver."""
    settings = (MIN_CHARS, MAX_BAD_SHARE, MIN_LETTER_SHARE, MIN_ALNUM_SHARE, SCAN_PIXELS, STOPWORD_CHECK_FROM,
                sorted(STOPWORDS), RASTER_ARGS, MAX_EDGE, TSV_ARGS)
    return f"{_tool_versions()}; policy={POLICY}; flags={hashlib.sha256(repr(settings).encode()).hexdigest()}"


def _run(cmd: list, data: bytes = None) -> bytes:
    try:
        r = subprocess.run(cmd, input=data, capture_output=True, timeout=PAGE_TIMEOUT)
    except subprocess.TimeoutExpired as e:
        raise OcrTimeout() from e
    if r.returncode != 0:
        raise OcrFailed(f"{cmd[0]} exit {r.returncode}")       # not its stderr: that can hold page text
    return r.stdout


def rasterize(pdf: str, index: int) -> bytes:
    """Page `index` of `pdf` as a greyscale PGM in memory."""
    return _run(["pdftoppm", *RASTER_ARGS, "-f", str(index + 1), "-l", str(index + 1), pdf])


def normalize(raw: bytes) -> bytes:
    """Greyscale PGM whose longest edge is at most MAX_EDGE (tesseract is told the 300 DPI)."""
    from PIL import Image
    try:
        with Image.open(io.BytesIO(raw)) as img:
            img = img.convert("L")
            img.thumbnail((MAX_EDGE, MAX_EDGE))
            out = io.BytesIO()
            img.save(out, "PPM")
    except (OSError, Image.DecompressionBombError) as e:
        raise OcrFailed("image not readable") from e
    return out.getvalue()


def ocr_page(image: bytes) -> tuple:
    """One tesseract call on `image` (stdin to TSV): returns (text, mean word confidence 0-100). Words are joined in
    their lines, lines within a paragraph by a newline, paragraphs by a blank line."""
    rows = csv.DictReader(io.StringIO(_run(["tesseract", "stdin", "stdout", *TSV_ARGS], image).decode("utf-8", "replace")),
                          delimiter="\t", quoting=csv.QUOTE_NONE)
    lines, confs = {}, []
    for row in rows:
        try:
            word = (row.get("text") or "").strip()
            if int(row["level"]) != 5 or not word:
                continue
            conf = float(row["conf"])
            lines.setdefault((row["block_num"], row["par_num"], row["line_num"]), []).append(word)
        except (ValueError, KeyError, TypeError):
            continue
        if conf >= 0:
            confs.append(conf)
    text, prev = "", None
    for (block, par, _), words in lines.items():
        text += ("" if prev is None else "\n" if prev == (block, par) else "\n\n") + " ".join(words)
        prev = (block, par)
    return text, round(sum(confs) / len(confs), 1) if confs else 0.0


def _layer_texts(path: str) -> list:
    import extract
    return extract.extract(path)


def _image_heavy(pdf) -> list:
    """Per-page scan flag for an open pikepdf document."""
    import extract
    return [any(w * h >= SCAN_PIXELS for w, h in extract.page_images(page)) for page in pdf.pages]


def _is_image(path: str) -> bool:
    with open(path, "rb") as fh:
        return fh.read(4).startswith((b"\x89PNG", b"\xff\xd8\xff", b"II*\x00", b"MM\x00*"))


def run(path: str, layer: list = None, announce=None) -> dict:
    """Returns {"pages": [...], "conf": [... or None], "source": ["layer"|"ocr", ...]}. `announce`, if given, receives
    once, before the first OCR, the extra seconds the OCR'd pages need."""
    import pikepdf
    if _is_image(path):
        with open(path, "rb") as fh:
            text, page_conf = ocr_page(normalize(fh.read()))
        return {"pages": [text], "conf": [page_conf], "source": ["ocr"]}
    pages, conf, source = [], [], []
    layer = layer if layer is not None else _layer_texts(path)
    with pikepdf.open(path) as pdf:             # one parse for the whole run: scan flags below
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
        text, page_conf = ocr_page(normalize(rasterize(path, i)))
        pages.append(text)
        conf.append(page_conf)
        source.append("ocr")
    return {"pages": pages, "conf": conf, "source": source}
