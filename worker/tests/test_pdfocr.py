# SPDX-License-Identifier: AGPL-3.0-or-later
"""Per-page OCR policy (ADR-0012): classify every page, OCR only what needs it, report confidence for OCR'd pages."""
import os
import subprocess
import tempfile
from pathlib import Path

import pytest

import fixtures as fx
import pdfocr

KEY = "hemoglobina glicosilada"
NATIVE = "La paciente fue derivada a nutricion y control en tres meses"
# Issue 17: born-digital clinical and statistical tables are mostly digits, so their letter share sits under
# MIN_LETTER_SHARE; their digits and function words are valid tabular content, not layer debris.
CLINICAL_TABLE = "\n".join([
    "Resultados de laboratorio de los pacientes de la unidad, semana 34:",
    "Ficha  Edad  HbA1c  Glucosa  Colesterol  Triglicéridos  IMC",
    "12.345  45  6,8  98  185  140  27,4",
    "12.346  52  7,2  105  201  165  29,1",
    "12.347  61  5,9  92  178  132  25,8",
    "12.348  38  8,4  132  224  198  31,6",
    "12.349  57  6,2  96  182  145  26,9",
])
STATS_TABLE = "\n".join([
    "Región  Casos 2024  Casos 2023  Tasa 2024  Variación",
    "Tarapacá  1.234  1.198  45,6  +2,1",
    "Antofagasta  2.345  2.401  51,2  -1,3",
    "Atacama  876  854  38,9  +0,7",
    "Coquimbo  1.567  1.502  42,3  -0,4",
    "Valparaíso  3.456  3.512  55,8  +1,9",
    "O'Higgins  1.890  1.922  47,6  -2,2",
    "Maule  2.012  1.987  44,1  +0,3",
    "Biobío  2.789  2.845  49,5  -1,1",
    "Araucanía  1.456  1.410  41,8  +2,4",
    "Los Lagos  1.678  1.655  43,2  -0,8",
])


@pytest.fixture
def scratch(tmp_path, monkeypatch):
    """The run's temp root. tempfile.gettempdir() caches its answer, so TMPDIR set here would not take effect."""
    root = tmp_path / "scratch"
    root.mkdir()
    monkeypatch.setattr(tempfile, "tempdir", str(root))
    return root


def has(text, words=KEY):
    t = " ".join(text.lower().split())
    return all(w in t for w in words.split())


# ---- classification ----
@pytest.mark.parametrize("text,expected", [
    ("La paciente fue derivada a nutricion y control en tres meses. Se indica dieta y ejercicio.", "native"),
    ("The patient was referred to nutrition and follow-up in three months for review.", "native"),
    ("", "image-only"),
    ("  \n ", "image-only"),
    ("a", "untrusted"),                       # 1-4 characters: a bare page number cannot be told from debris
    ("3 1", "untrusted"),
    ("#@!$%^&*()_+{}|:<>?~" * 6, "untrusted"),
    ("��� xx �" * 10, "untrusted"),
    ("qzxv wjkp bnmt rtyu plkj hgfd sdfg" * 5, "untrusted"),
    ("qzxv wjkp bnmt 612934 580271 934682 158340 726195" * 4, "untrusted"),   # digits never mask gibberish words
    ("12.345 6,8 98 185 140 27,4" * 3, "native"),      # a table's continuation page: digits carry the content
    ("x12345#*#*" * 6, "native"),                      # alnum share exactly at MIN_ALNUM_SHARE
    ("x1234#*#*#" * 6, "untrusted"),                   # alnum share just under it: symbol noise, not a table
])
def test_classify(text, expected):
    assert pdfocr.classify(text) == expected


def test_short_but_real_text_is_native():
    assert pdfocr.classify("Página 3 de 10") == "native"


def test_numeric_heavy_born_digital_tables_are_native():
    """Issue 17: a lab or statistical table holds mostly digits, so classify() judged it by letter share alone and
    threw its exact text away for OCR output."""
    assert pdfocr.classify(CLINICAL_TABLE) == "native"
    assert pdfocr.classify(STATS_TABLE) == "native"


# ---- image-dominated pages ----
def test_plausible_text_on_an_image_dominated_page_is_not_trusted():
    prose = "La paciente fue derivada a nutricion y control en tres meses. Se indica dieta y ejercicio."
    assert pdfocr.classify(prose) == "native"
    assert pdfocr.classify(prose, image_heavy=True) == "untrusted"
    assert pdfocr.classify("", image_heavy=True) == "image-only"


# ---- pipeline ----
def test_native_pages_are_kept_without_ocr(tmp_path, monkeypatch):
    monkeypatch.setattr(pdfocr, "ocr_page", lambda *a, **k: pytest.fail("no OCR for a native page"))
    pdf = fx.pdf_text(tmp_path / "n.pdf", text="La paciente fue derivada a nutricion y control en tres meses", pages=2)
    out = pdfocr.run(pdf)
    assert out["source"] == ["layer", "layer"] and out["conf"] == [None, None]
    assert "derivada a nutricion" in out["pages"][0]


def test_a_numeric_heavy_table_page_is_kept_from_its_layer_without_ocr(tmp_path, monkeypatch):
    """Issue 17: --force-ocr on a born-digital numeric table replaced exact decimals with Tesseract output."""
    monkeypatch.setattr(pdfocr, "ocr_page", lambda *a, **k: pytest.fail("no OCR for a born-digital numeric table"))
    out = pdfocr.run(fx.pdf_text(tmp_path / "t.pdf", text=CLINICAL_TABLE, pages=1))
    assert out["source"] == ["layer"] and out["conf"] == [None]
    assert "6,8" in out["pages"][0] and "27,4" in out["pages"][0]


def test_scanned_page_is_ocrd_with_confidence(tmp_path):
    out = pdfocr.run(fx.scan_pdf(tmp_path / "s.pdf"))
    assert out["source"] == ["ocr"] and has(out["pages"][0])
    assert 50 <= out["conf"][0] <= 100


@pytest.mark.parametrize("angle", [90, 180, 270])
def test_rotated_scans_are_read(tmp_path, angle):
    out = pdfocr.run(fx.scan_pdf(tmp_path / f"r{angle}.pdf", rotate=angle))
    assert has(out["pages"][0]), out["pages"][0][:200]


@pytest.mark.parametrize("lines", [fx.LINES, ["Informe de laboratorio", "", "Hemoglobina glicosilada 6,8 por ciento."], ["Hemoglobina glicosilada"]],
                         ids=["4-lines", "2-lines", "1-line"])
def test_upright_sparse_pages_are_not_rotated_by_mistake(tmp_path, lines):
    out = pdfocr.run(fx.scan_pdf(tmp_path / "u.pdf", lines=lines))
    assert has(out["pages"][0]), out["pages"][0][:200]


def test_a_page_with_only_a_page_number_is_ocrd(tmp_path):
    out = pdfocr.run(fx.pdf_text(tmp_path / "num.pdf", text="3", pages=1))
    assert out["source"] == ["ocr"]


@pytest.mark.parametrize("call", [lambda p: pdfocr.rasterize(p, 0), lambda p: pdfocr.ocr_page(b"png")], ids=["raster", "tesseract"])
def test_a_tool_timeout_is_an_ocr_timeout(tmp_path, monkeypatch, call):
    import subprocess
    def slow(cmd, *a, **k):
        raise subprocess.TimeoutExpired(cmd, 1)
    monkeypatch.setattr(pdfocr.subprocess, "run", slow)
    with pytest.raises(pdfocr.OcrTimeout):
        call(str(tmp_path / "x.pdf"))


def test_a_scan_wrapped_in_a_form_xobject_is_still_a_scan(tmp_path):
    import pikepdf
    p = fx.pdf_with_image(tmp_path / "f.pdf", 2000, 1500, in_form=True)
    with pikepdf.open(p) as pdf:
        assert pdfocr._image_heavy(pdf) == [True]


def test_a_garbage_text_layer_is_replaced_by_ocr(tmp_path):
    out = pdfocr.run(fx.scan_pdf(tmp_path / "g.pdf", garbage_layer=True))
    assert out["source"] == ["ocr"] and has(out["pages"][0]) and "#@!" not in out["pages"][0]


def test_mixed_document_is_decided_page_by_page(tmp_path):
    native = fx.pdf_text(tmp_path / "n.pdf", text="La paciente fue derivada a nutricion y control en tres meses")
    scan = fx.scan_pdf(tmp_path / "s.pdf")
    out = pdfocr.run(fx.merge_pdfs(tmp_path / "m.pdf", [native, scan, native]))
    assert out["source"] == ["layer", "ocr", "layer"]
    assert out["conf"][0] is None and out["conf"][1] is not None
    assert has(out["pages"][1]) and "derivada" in out["pages"][2]


def test_the_source_pdf_is_opened_once_no_matter_how_many_pages_need_ocr(tmp_path, monkeypatch):
    """Issue 16: scan detection and per-page extraction share one pikepdf parse; before, every OCR'd page reopened
    the whole document (O(N^2) on multi-page scans)."""
    import pikepdf
    monkeypatch.setattr(pdfocr, "ocr_page", lambda *a, **k: ("texto ocr", 50.0))
    real_open, opens = pikepdf.open, []

    def counting(path, *a, **k):
        opens.append(str(path))
        return real_open(path, *a, **k)

    monkeypatch.setattr(pikepdf, "open", counting)
    pdf = fx.pdf_text(tmp_path / "m.pdf", text="#@!", pages=3)      # every layer is debris: all pages are OCR'd
    out = pdfocr.run(pdf, layer=["", "", ""])
    assert out["source"] == ["ocr", "ocr", "ocr"]
    assert opens == [pdf]                                            # one open, not one per page


def test_a_page_tree_pypdf_counts_one_page_fewer_never_drops_a_page(tmp_path, monkeypatch):
    """Issue 100: the text layer held one entry fewer than pikepdf's page list, so run() silently dropped the
    trailing pages of the document with no skip reason."""
    import pikepdf
    monkeypatch.setattr(pdfocr, "ocr_page", lambda *a, **k: pytest.fail("native pages are not OCR'd"))
    p = fx.pdf_miscounted_kid(tmp_path / "m.pdf")
    with pikepdf.open(p) as pdf:
        n = len(pdf.pages)
    out = pdfocr.run(p)
    assert len(out["pages"]) == len(out["conf"]) == len(out["source"]) == n
    assert out["source"] == ["layer"] * n and out["conf"] == [None] * n


@pytest.mark.parametrize("layer", [["", ""], ["", "", "", ""]], ids=["short", "long"])
def test_a_layer_that_miscounts_the_pages_is_corrupt_before_any_ocr(tmp_path, monkeypatch, layer):
    """Issue 100: a layer shorter than pikepdf's page list silently truncated the run's answer, while a longer one
    indexed a page that does not exist and failed the job as `internal`."""
    import extract
    monkeypatch.setattr(pdfocr, "ocr_page", lambda *a, **k: pytest.fail("no OCR before the layer is checked"))
    with pytest.raises(extract.Corrupt):
        pdfocr.run(fx.pdf_text(tmp_path / "m.pdf", pages=3), layer=layer)


def tool_calls(monkeypatch):
    """Records every command pdfocr hands to subprocess.run, still running it."""
    real, cmds = subprocess.run, []

    def spy(cmd, *a, **k):
        cmds.append(cmd)
        return real(cmd, *a, **k)

    monkeypatch.setattr(pdfocr.subprocess, "run", spy)
    return cmds


def test_ocr_writes_no_file_and_rasterises_to_stdout(tmp_path, monkeypatch, scratch):
    """Every page is rasterised in memory (pdftoppm with no output root writes to stdout) and read through tesseract's stdin: nothing lands
    in the temp root or beside the source."""
    cmds = tool_calls(monkeypatch)
    path = fx.scan_pdf(tmp_path / "s.pdf")
    before = sorted(os.listdir(tmp_path))
    out = pdfocr.run(path)
    assert has(out["pages"][0]), out["pages"][0][:200]
    assert [c[0] for c in cmds] == ["pdftoppm", "tesseract"]
    assert cmds[0][-1] == str(path) and cmds[1][1:3] == ["stdin", "stdout"]
    assert list(scratch.iterdir()) == [] and sorted(os.listdir(tmp_path)) == before


def test_a_scan_is_rasterised_and_read_once_per_page_with_inversion_off(tmp_path, monkeypatch):
    cmds = tool_calls(monkeypatch)
    pdfocr.run(fx.merge_pdfs(tmp_path / "m.pdf", [fx.scan_pdf(tmp_path / "a.pdf"), fx.scan_pdf(tmp_path / "b.pdf")]))
    assert [c[0] for c in cmds] == ["pdftoppm", "tesseract", "pdftoppm", "tesseract"]
    assert all("tessedit_do_invert=0" in c for c in cmds if c[0] == "tesseract")
    assert [c[c.index("-f") + 1] for c in cmds if c[0] == "pdftoppm"] == ["1", "2"]


TSV_HEAD = "level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n"


def tsv(*rows):
    """rows: (block, par, line, conf, text) words; a block-level row and an empty-text word are added as noise."""
    body = "2\t1\t1\t0\t0\t0\t0\t0\t9\t9\t-1\t\n5\t1\t1\t1\t1\t9\t0\t0\t9\t9\t-1\t\n"
    return (TSV_HEAD + body + "".join(f"5\t1\t{b}\t{p}\t{ln}\t1\t0\t0\t9\t9\t{c}\t{t}\n" for b, p, ln, c, t in rows)).encode()


def test_text_and_confidence_come_from_one_tsv_keeping_lines_and_paragraphs(monkeypatch):
    rows = [(1, 1, 1, 90, "Informe"), (1, 1, 1, 80, "de"), (1, 1, 2, 70, "laboratorio"), (1, 2, 1, 60, "Hemoglobina"),
            (2, 1, 1, 50, "Control"), (2, 1, 1, -1, "ruido")]
    monkeypatch.setattr(pdfocr, "_run", lambda cmd, data=None: tsv(*rows))
    assert pdfocr.ocr_page(b"png") == ("Informe de\nlaboratorio\n\nHemoglobina\n\nControl ruido", 70.0)


def test_a_page_with_no_words_is_empty_text_and_zero_confidence(monkeypatch):
    monkeypatch.setattr(pdfocr, "_run", lambda cmd, data=None: tsv())
    assert pdfocr.ocr_page(b"png") == ("", 0.0)


def test_a_tool_failure_message_carries_the_exit_status_only(tmp_path):
    with pytest.raises(pdfocr.OcrFailed) as e:
        pdfocr.rasterize(str(tmp_path / "missing.pdf"), 0)
    assert "pdftoppm exit" in str(e.value)


@pytest.mark.parametrize("size,expected", [(4999, 4999), (5000, 5000), (5001, 5000), (7000, 5000)])
def test_the_longest_edge_is_capped(size, expected):
    import io
    from PIL import Image
    raw = io.BytesIO()
    Image.new("RGB", (size, 40), (255, 255, 255)).save(raw, "PNG")
    with Image.open(io.BytesIO(pdfocr.normalize(raw.getvalue()))) as img:
        assert img.mode == "L" and img.size[0] == expected


def test_a_page_that_times_out_fails_the_job_as_a_timeout(tmp_path, monkeypatch):
    def slow(*a, **k):
        raise pdfocr.OcrTimeout()
    monkeypatch.setattr(pdfocr, "ocr_page", slow)
    with pytest.raises(pdfocr.OcrTimeout):
        pdfocr.run(fx.scan_pdf(tmp_path / "s.pdf"))


@pytest.mark.parametrize("make", [
    lambda p: fx.scan_pdf(p / "s.pdf"),
    lambda p: fx.scan_image().save(p / "s.png") or str(p / "s.png"),
], ids=["pdf", "png"])
def test_a_slow_page_is_read_once(tmp_path, monkeypatch, make):
    """Issue 48: a slow page is read by one tesseract call, never read again and stored as empty text."""
    import os
    path = make(tmp_path)
    bin_dir, log = fx.slow_tesseract(tmp_path, 1)
    monkeypatch.setenv("PATH", f"{bin_dir}:{os.environ['PATH']}")
    out = pdfocr.run(path)
    assert has(out["pages"][0]), out["pages"][0][:200]
    assert log.read_text().splitlines() == ["ocr"]


def test_ocr_version_changes_with_the_policy(monkeypatch):
    a = pdfocr.version()
    monkeypatch.setattr(pdfocr, "POLICY", "perpage-test-policy")
    pdfocr.version.cache_clear()
    assert pdfocr.version() != a
    pdfocr.version.cache_clear()


# ---- ocr_ver (issue 101) ----
@pytest.mark.parametrize("name,value", [
    ("MAX_EDGE", 4000),
    ("MIN_CHARS", 6),
    ("MAX_BAD_SHARE", 0.03),
    ("MIN_LETTER_SHARE", 0.6),
    ("MIN_ALNUM_SHARE", 0.7),
    ("SCAN_PIXELS", 2_000_000),
    ("STOPWORD_CHECK_FROM", 40),
    ("STOPWORDS", pdfocr.STOPWORDS | {"nueva"}),
], ids=["max-edge", "min-chars", "max-bad-share", "min-letter-share", "min-alnum-share", "scan-pixels",
        "stopword-check-from", "stopwords"])
def test_ocr_version_changes_with_each_policy_setting(monkeypatch, name, value):
    """Issue 101: ocr_ver is derived from the values the policy uses, so tuning a classification threshold or the
    stopword list changes it without a manual POLICY bump (ADR-0012 decision 4)."""
    a = pdfocr.version()
    monkeypatch.setattr(pdfocr, name, value)
    pdfocr.version.cache_clear()
    assert pdfocr.version() != a
    pdfocr.version.cache_clear()


@pytest.mark.parametrize("name", ["RASTER_ARGS", "TSV_ARGS"])
def test_ocr_version_changes_with_an_output_affecting_tool_argument(monkeypatch, name):
    """Issue 101: the arguments of the one rasterisation and the one tesseract call change the stored text, so ocr_ver
    digests them."""
    a = pdfocr.version()
    monkeypatch.setattr(pdfocr, name, (*getattr(pdfocr, name), "-x"))
    pdfocr.version.cache_clear()
    assert pdfocr.version() != a
    pdfocr.version.cache_clear()


def test_a_page_timeout_change_keeps_ocr_version(monkeypatch):
    """Issue 101: PAGE_TIMEOUT is a resource limit, not a policy setting:
    deployments differ in timeouts without getting a different ocr_ver."""
    a = pdfocr.version()
    monkeypatch.setattr(pdfocr, "PAGE_TIMEOUT", 60)
    pdfocr.version.cache_clear()
    assert pdfocr.version() == a
    pdfocr.version.cache_clear()


def test_ocr_version_keeps_the_policy_name_and_the_answer_bound():
    """The worker's answer check (main.py) and aps_search.write_result's SQL cap ocr_ver at 300 characters, and the
    policy name stays human-readable in it (issue 101)."""
    v = pdfocr.version()
    assert f"policy={pdfocr.POLICY}" in v
    assert len(v) <= 300


def test_the_tesseract_command_is_built_from_the_arguments_the_version_digests(monkeypatch):
    """Issue 101: the command ocr_page runs uses TSV_ARGS, the same definition version() digests, so the command and
    ocr_ver cannot drift apart."""
    cmds = []
    monkeypatch.setattr(pdfocr, "_run", lambda cmd, data=None: cmds.append(cmd) or tsv())
    pdfocr.ocr_page(b"png")
    assert cmds == [["tesseract", "stdin", "stdout", *pdfocr.TSV_ARGS]]


@pytest.mark.parametrize("make", [
    lambda p: fx.scan_pdf(p / "s.pdf"),
    lambda p: fx.scan_image().save(p / "s.png") or str(p / "s.png"),
], ids=["pdf", "png"])
def test_a_scan_and_an_image_both_report_real_confidence(tmp_path, make):
    conf = pdfocr.run(make(tmp_path))["conf"][0]
    assert conf is not None and 50 < conf <= 100


def test_images_are_ocrd_as_one_page(tmp_path):
    p = tmp_path / "scan.png"
    fx.scan_image().save(p)
    out = pdfocr.run(str(p))
    assert out["source"] == ["ocr"] and has(out["pages"][0])


REVERSED = " ".join(w[::-1] for w in "la paciente fue derivada a nutricion y control en tres meses de la unidad".split())


@pytest.mark.parametrize("visible", [False, True], ids=["invisible", "visible"])
def test_a_plausible_looking_wrong_layer_under_a_scan_is_replaced(tmp_path, visible):
    """The S0 'fake layer' kinds: a short line of reversed words that passes the vocabulary test."""
    out = pdfocr.run(fx.scan_pdf(tmp_path / "f.pdf", layer_text=REVERSED, visible=visible))
    assert out["source"] == ["ocr"] and has(out["pages"][0])
    if not visible:
        assert "etneicap" not in out["pages"][0]


def test_a_small_logo_does_not_turn_a_born_digital_page_into_a_scan(tmp_path, monkeypatch):
    monkeypatch.setattr(pdfocr, "ocr_page", lambda *a, **k: pytest.fail("a logo is not a scan"))
    out = pdfocr.run(fx.native_with_logo(tmp_path / "l.pdf"))
    assert out["source"] == ["layer"] and "derivada" in out["pages"][0]


def test_an_unreadable_image_fails_without_its_bytes_in_the_message(tmp_path):
    path = tmp_path / "bad.png"
    path.write_bytes(b"\x89PNG\r\n\x1a\n" + b"SECRETJUNK" * 50)
    with pytest.raises(pdfocr.OcrFailed) as e:
        pdfocr.run(str(path))
    assert "image not readable" in str(e.value)
    assert "SECRETJUNK" not in str(e.value)
