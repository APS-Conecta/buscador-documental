# SPDX-License-Identifier: AGPL-3.0-or-later
"""process(): every failure the loop can meet ends in a reported or abandoned job, never an exception that kills the worker."""
import hashlib
import json
import psycopg
import pytest
import requests
import sys

import client as bdclient
import jobbox
import main
import pdfocr


class FakeConn:
    def __init__(self, raise_on=None):
        self.calls, self.raise_on = [], raise_on

    def execute(self, sql, params=()):
        self.calls.append((sql.split("(")[0].strip(), params))
        if self.raise_on and self.raise_on[0] in sql:
            raise self.raise_on[1]


class FakeApi:
    def __init__(self, meta=None, meta_exc=None, size=4):
        self._meta = meta or {"mime": "application/pdf", "etag": "e", "size": size}
        self.meta_exc = meta_exc
        self.downloaded = False

    def meta(self, *a):
        if self.meta_exc:
            raise self.meta_exc
        return self._meta

    def download(self, file_id, job_id, epoch, etag, fh):
        self.downloaded = True
        fh.write(b"%PDF")
        return "h", 4


@pytest.fixture(autouse=True)
def quiet_heartbeat(monkeypatch):
    class H:
        lost = False

        def __init__(self, *a): self.stop = type("E", (), {"set": lambda s: None})()
        def start(self): pass
    monkeypatch.setattr(main, "Heartbeat", H)


def run(conn, api):
    return main.process(conn, api, "dsn", 1, 1, 7)


def written_rows(conn):
    """The page rows of the worker's write_result call (params[4])."""
    return json.loads([c for c in conn.calls if "write_result" in c[0]][0][1][4])


def test_connection_errors_abandon_the_job(monkeypatch):
    assert run(FakeConn(), FakeApi(meta_exc=requests.ConnectionError("down"))) == "abandoned"
    assert run(FakeConn(), FakeApi(meta_exc=requests.Timeout())) == "abandoned"


def test_rejected_request_and_bad_body_abandon_the_job():
    assert run(FakeConn(), FakeApi(meta_exc=ValueError("428"))) == "abandoned"
    assert run(FakeConn(), FakeApi(meta_exc=requests.exceptions.JSONDecodeError("x", "", 0))) == "abandoned"


def test_oversized_file_is_failed_before_download():
    conn, api = FakeConn(), FakeApi(size=main.MAX_BYTES + 1)
    assert run(conn, api) == "failed:too_large"
    assert not api.downloaded


def test_a_server_encrypted_file_is_skipped_as_such_before_any_byte_is_fetched():
    """The meta `encrypted` flag is Nextcloud server-side encryption, not a document password (issue 64)."""
    conn, api = FakeConn(), FakeApi(meta={"mime": "application/pdf", "etag": "e", "size": 4, "encrypted": True})
    assert run(conn, api) == "failed:server_encrypted"
    assert [c[1] for c in conn.calls if "fail_job" in c[0]] == [(1, 1, "server_encrypted", False)]
    assert not api.downloaded


def test_too_many_pages_is_failed_not_crashed(monkeypatch):
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["x"] * (main.MAX_PAGES + 1)})
    conn = FakeConn()
    assert run(conn, FakeApi()) == "failed:too_large"
    assert any("fail_job" in c[0] for c in conn.calls)


def test_payload_too_large_from_the_database_is_reported(monkeypatch):
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["texto"]})
    err = psycopg.errors.RaiseException("payload_too_large")
    conn = FakeConn(raise_on=("write_result", err))
    assert run(conn, FakeApi()) == "failed:too_large"


def test_unknown_database_errors_still_surface(monkeypatch):
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["texto"]})
    conn = FakeConn(raise_on=("write_result", psycopg.errors.RaiseException("boom")))
    with pytest.raises(psycopg.errors.Error):
        run(conn, FakeApi())


def test_client_rejects_unexpected_statuses_and_short_bodies():
    class R:
        status_code = 400
    with pytest.raises(ValueError):
        bdclient.WorkerClient("http://x", "w", "s")._check(R())


@pytest.mark.parametrize("reason,expected", [
    ("timeout", "failed:timeout"), ("ocr_failed", "failed:ocr_failed"), ("unsafe", "failed:unsafe"),
    ("corrupt", "failed:corrupt"), ("encrypted", "failed:encrypted"), ("too_large", "failed:too_large")])
def test_parser_errors_become_the_matching_failure(monkeypatch, reason, expected):
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "error", "reason": reason})
    conn = FakeConn()
    assert run(conn, FakeApi()) == expected
    retry = [c for c in conn.calls if "fail_job" in c[0]][0][1][3]
    assert retry is (reason in ("timeout", "ocr_failed"))


def test_an_answer_over_the_cap_is_too_large_and_not_retried(monkeypatch, tmp_path):
    monkeypatch.setattr(main.jobbox, "RESULT_MAX", 100)
    answer = tmp_path / "out.json"
    answer.write_text('{"status": "ok", "pages": ["%s"]}' % ("x" * 1000))
    monkeypatch.setattr(main, "parse", lambda *a: main.jobbox._read_answer(str(answer)))
    conn = FakeConn()
    assert run(conn, FakeApi()) == "failed:too_large"
    assert [c for c in conn.calls if "fail_job" in c[0]][0][1][3] is False


def test_unknown_parser_reason_is_failed_as_ocr_failed(monkeypatch):
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "error", "reason": "weird"})
    assert run(FakeConn(), FakeApi()) == "failed:ocr_failed"


def test_parser_down_abandons_the_job(monkeypatch):
    def down(*a):
        raise main.jobbox.ParserUnavailable("j")
    monkeypatch.setattr(main, "parse", down)
    assert run(FakeConn(), FakeApi()) == "abandoned"


@pytest.mark.parametrize("mime", [
    "application/pdf", "text/plain", "text/markdown", "image/png", "image/jpeg", "image/tiff",
    "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
    "application/vnd.openxmlformats-officedocument.presentationml.presentation",
    "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    "application/vnd.oasis.opendocument.text"])
def test_supported_mime_types_reach_the_parser(monkeypatch, mime):
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["texto"]})
    api = FakeApi(meta={"mime": mime, "etag": "e", "size": 4})
    assert run(FakeConn(), api) == "indexed"


def test_unsupported_mime_type_is_skipped_not_parsed(monkeypatch):
    called = []
    monkeypatch.setattr(main, "parse", lambda *a: called.append(1))
    assert run(FakeConn(), FakeApi(meta={"mime": "application/x-msdownload", "etag": "e", "size": 4})) == "failed:unsupported"
    assert not called


def test_confidence_and_source_reach_write_result(monkeypatch):
    import json
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["uno", "dos"], "conf": [None, 91.5],
                                                    "source": ["layer", "ocr"], "ocr_ver": "ver-x"})
    conn = FakeConn()
    assert run(conn, FakeApi()) == "indexed"
    call = [c for c in conn.calls if "write_result" in c[0]][0][1]
    rows = json.loads(call[4])
    assert [(r["source"], r["ocr_conf"]) for r in rows] == [("layer", None), ("ocr", 91.5)]
    assert call[6] == "ver-x"


def test_answers_without_confidence_still_index(monkeypatch):
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["uno"]})
    conn = FakeConn()
    assert run(conn, FakeApi()) == "indexed"
    assert written_rows(conn) == [{"page_no": 1, "text": "uno", "ocr_conf": None, "source": "ocr"}]


def test_page_text_reaches_the_index_as_nfc(monkeypatch):
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["Arti\u0301culo 1.- informacio\u0301n ma\u0301s"]})
    conn = FakeConn()
    assert run(conn, FakeApi()) == "indexed"
    assert written_rows(conn)[0]["text"] == "Art\u00edculo 1.- informaci\u00f3n m\u00e1s"
    chunks = json.loads([c for c in conn.calls if "write_result" in c[0]][0][1][5])
    assert chunks[0]["heading"] == "Art\u00edculo 1"
    assert chunks[0]["text"] == "Art\u00edculo 1.-\ninformaci\u00f3n m\u00e1s"


# ---------- S2 review fixes: a bad answer never kills the worker ----------
BAD_ANSWERS = [
    [], "x", None, {"status": "ok"}, {"status": "ok", "pages": "text"}, {"status": "ok", "pages": [1, 2]},
    {"status": "ok", "pages": ["a", "b"], "conf": [90.0]}, {"status": "ok", "pages": ["a"], "conf": [float("nan")]},
    {"status": "ok", "pages": ["a"], "conf": [250.0]}, {"status": "ok", "pages": ["a"], "source": ["weird"]},
    {"status": "ok", "pages": ["a"], "ocr_ver": 5}, {"status": "maybe"},
]


@pytest.mark.parametrize("answer", BAD_ANSWERS, ids=[str(i) for i in range(len(BAD_ANSWERS))])
def test_a_malformed_parser_answer_is_a_terminal_internal_failure(monkeypatch, answer):
    monkeypatch.setattr(main, "parse", lambda *a: answer)
    assert run(FakeConn(), FakeApi()) == "failed:internal"


def test_an_unexpected_error_abandons_the_job_instead_of_killing_the_worker(monkeypatch):
    def boom(*a):
        raise RuntimeError("bug")
    monkeypatch.setattr(main, "parse", boom)
    assert run(FakeConn(), FakeApi()) == "abandoned"


def test_disk_errors_on_the_shared_volume_abandon_the_job(monkeypatch):
    def full(*a):
        raise OSError(28, "No space left on device")
    monkeypatch.setattr(main, "parse", full)
    assert run(FakeConn(), FakeApi()) == "abandoned"


def test_text_beyond_the_payload_cap_is_too_large_before_chunking(monkeypatch):
    monkeypatch.setattr(main, "MAX_TEXT_CHARS", 100)
    monkeypatch.setattr(main.chunk, "split", lambda p: pytest.fail("must not chunk"))
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["x" * 101]})
    assert run(FakeConn(), FakeApi()) == "failed:too_large"


MIB = 1024 * 1024


@pytest.mark.parametrize("size,ocr_pages,budget", [
    (int(2.3 * MIB), 40, 680),             # issue 46: a compact B/W scan needs 40 x 13 s = 520 s; size alone gave 160 s
    (1000, 1, 133),                        # a hung one-page scan under 1 MiB frees the parser well within 300 s
    (1000, 0, 120),
    (250 * MIB, 300, jobbox.MAX_TIMEOUT),
    (1000, 300, jobbox.MAX_TIMEOUT),
], ids=["compact-40-page-scan", "one-page-scan", "no-ocr", "250-mib", "300-page-scan"])
def test_the_parse_budget_is_the_size_allowance_plus_the_ocr_pages(tmp_path, size, ocr_pages, budget):
    res = str(tmp_path / "j.json.tmp")
    jobbox.announce(res, ocr_pages * pdfocr.OCR_PAGE_SECONDS)
    assert jobbox.granted(main.timeout_for(size), res) == budget


def test_parser_detail_is_logged_without_control_characters(monkeypatch, caplog):
    monkeypatch.setenv("BD_DEBUG_PARSER", "1")                  # only in debug mode is the detail logged at all
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "error", "reason": "ocr_failed", "detail": "a\rb\x1b[31mc\x0bd e"})
    with caplog.at_level("WARNING", logger="bd-worker"):
        run(FakeConn(), FakeApi())
    msg = [r.getMessage() for r in caplog.records if "parser detail" in r.getMessage()][0]
    assert not any(ch in msg for ch in "\r\x1b\x0b ")


# ---------- S3: the worker refuses a schema it does not know ----------
class VersionConn:
    def __init__(self, version=None, error=None):
        self.version, self.error = version, error

    def execute(self, sql, params=()):
        if self.error:
            raise self.error
        assert "schema_version" in sql
        return type("R", (), {"fetchone": lambda s: (self.version,)})()


def test_the_supported_schema_passes():
    main.check_schema(VersionConn(main.SUPPORTED_SCHEMA))


@pytest.mark.parametrize("version", [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 99])
def test_an_unknown_schema_stops_the_worker_with_a_clear_message(version):
    with pytest.raises(SystemExit) as e:
        main.check_schema(VersionConn(version))
    assert str(main.SUPPORTED_SCHEMA) in str(e.value) and str(version) in str(e.value)


def test_a_missing_schema_function_stops_the_worker_too():
    with pytest.raises(SystemExit):
        main.check_schema(VersionConn(error=psycopg.errors.UndefinedFunction("no such function")))


def test_rejected_credentials_stop_the_worker_instead_of_burning_attempts():
    """A stale secret or a skewed clock must not make the loop claim, fail and re-claim files until they are skipped for good."""
    with pytest.raises(bdclient.AuthError):
        run(FakeConn(), FakeApi(meta_exc=bdclient.AuthError()))


def test_run_guarded_exits_with_a_clear_one_line_note_on_rejected_credentials(monkeypatch, capsys):
    monkeypatch.setattr(main, "main", lambda: (_ for _ in ()).throw(bdclient.AuthError()))
    with pytest.raises(SystemExit) as e:
        main.run_guarded()
    assert e.value.code == 3
    assert "rejected the worker credentials" in capsys.readouterr().err


def test_text_with_lone_surrogates_is_cleaned_before_it_reaches_the_database(monkeypatch):
    seen = {}
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["hola \ud83d mundo\x00"]})
    monkeypatch.setattr(main.chunk, "split", lambda pages: seen.setdefault("pages", pages) and [])
    run(FakeConn(), FakeApi())
    assert seen["pages"] == ["hola � mundo"]


def test_a_database_data_error_fails_the_file_as_corrupt_and_the_worker_goes_on(monkeypatch):
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["texto"]})
    conn = FakeConn(raise_on=("write_result", psycopg.errors.InvalidTextRepresentation("invalid input syntax for type json")))
    assert run(conn, FakeApi()) == "failed:corrupt"
    assert any("fail_job" in c[0] for c in conn.calls)


def test_secrets_can_come_from_files(monkeypatch, tmp_path):
    f = tmp_path / "s"
    f.write_text("from-a-file\n")
    monkeypatch.setenv("BD_X_FILE", str(f))
    assert main.env_or_file("BD_X") == "from-a-file"
    monkeypatch.delenv("BD_X_FILE")
    monkeypatch.setenv("BD_X", "plain")
    assert main.env_or_file("BD_X") == "plain"


# ---------- issue 30: a stale recorded size, not a changing file, is the common mismatch ----------
class StaleApi(FakeApi):
    """meta() keeps the recorded size; each download streams the next of the given bodies (issue 30)."""

    def __init__(self, size, bodies):
        super().__init__(meta={"mime": "application/pdf", "etag": "e", "size": size})
        self.bodies = list(bodies)
        self.downloads = 0

    def download(self, file_id, job_id, epoch, etag, fh):
        self.downloads += 1
        body = self.bodies.pop(0)
        fh.write(body)
        return hashlib.sha256(body).hexdigest(), len(body)


def test_a_consistently_stale_size_is_read_twice_and_indexed(monkeypatch):
    sizes = []
    monkeypatch.setattr(main, "parse", lambda job_id, epoch, path, size: sizes.append(size) or {"status": "ok", "pages": ["texto"]})
    api = StaleApi(5000, [b"x" * 4820, b"x" * 4820])
    assert run(FakeConn(), api) == "indexed"
    assert api.downloads == 2
    assert sizes == [4820], "the parse budget follows the streamed size, not the stale recorded one"


@pytest.mark.parametrize("bodies", [
    [b"x" * 4820, b"y" * 4820],      # same length, a different SHA: the file is changing under us
    [b"x" * 4820, b"x" * 4000],      # the second read settled on another length
], ids=["sha", "length"])
def test_two_reads_that_disagree_abandon_the_job(monkeypatch, bodies):
    monkeypatch.setattr(main, "parse", lambda *a: pytest.fail("must not parse a body that is not stable"))
    api = StaleApi(5000, bodies)
    assert run(FakeConn(), api) == "abandoned"
    assert api.downloads == 2


def test_the_second_read_runs_at_the_cap_and_not_over_it(monkeypatch):
    monkeypatch.setattr(main, "MAX_BYTES", 100)
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["texto"]})
    at = StaleApi(4, [b"x" * 100, b"x" * 100])
    assert run(FakeConn(), at) == "indexed"
    assert at.downloads == 2
    over = StaleApi(4, [b"x" * 101])
    assert run(FakeConn(), over) == "abandoned"
    assert over.downloads == 1, "a body over the cap is never read a second time"


def test_a_matching_size_still_reads_once(monkeypatch):
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["texto"]})
    api = StaleApi(4, [b"%PDF"])
    assert run(FakeConn(), api) == "indexed"
    assert api.downloads == 1


# ---------- issue 30: the loop stops claiming below the 1 GiB floor on the work volume ----------
def free_bytes(n):
    return lambda path: type("Usage", (), {"free": n})()


def notes(conn):
    return [c[1] for c in conn.calls if "worker_note" in c[0]]


def test_below_the_floor_the_pause_is_recorded(monkeypatch):
    conn = FakeConn()
    monkeypatch.setattr(main.shutil, "disk_usage", free_bytes(main.LOW_DISK_FLOOR - 1))
    assert main.check_disk(conn, False) is True
    assert notes(conn) == [("low_disk",)]


def test_at_the_floor_claiming_is_not_paused(monkeypatch):
    conn = FakeConn()
    monkeypatch.setattr(main.shutil, "disk_usage", free_bytes(main.LOW_DISK_FLOOR))
    assert main.check_disk(conn, False) is False
    assert notes(conn) == []


def test_recovery_clears_the_pause_and_a_steady_state_writes_nothing(monkeypatch):
    conn = FakeConn()
    monkeypatch.setattr(main.shutil, "disk_usage", free_bytes(main.LOW_DISK_FLOOR - 1))
    assert main.check_disk(conn, False) is True
    monkeypatch.setattr(main.shutil, "disk_usage", free_bytes(main.LOW_DISK_FLOOR * 2))
    assert main.check_disk(conn, True) is False
    monkeypatch.setattr(main.shutil, "disk_usage", free_bytes(main.LOW_DISK_FLOOR * 2))
    assert main.check_disk(conn, False) is False
    assert notes(conn) == [("low_disk",), (None,)]


class LoopConn:
    """The loop's connection: schema_version() answers, worker_note is recorded."""

    def __init__(self):
        self.calls = []

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False

    def execute(self, sql, params=()):
        self.calls.append((sql.split("(")[0].strip(), params))
        return type("R", (), {"fetchone": lambda s: (main.SUPPORTED_SCHEMA,)})()


class Done(Exception):
    pass


def test_the_loop_records_the_pause_and_claims_nothing_below_the_floor(monkeypatch):
    conn = LoopConn()
    monkeypatch.setattr(main.psycopg, "connect", lambda *a, **k: conn)
    monkeypatch.setattr(main, "run_once", lambda *a, **k: pytest.fail("must not claim below the floor"))
    monkeypatch.setattr(main.shutil, "disk_usage", free_bytes(0))
    monkeypatch.setattr(sys, "argv", ["main", "--once"])
    for k in ("BD_DB_DSN", "BD_WORKER_ID", "BD_BASE_URL", "BD_WORKER_SECRET"):
        monkeypatch.setenv(k, "x")
    main.main()
    assert notes(conn) == [("low_disk",)]


def test_a_restart_on_a_recovered_volume_clears_the_persisted_pause_note(monkeypatch):
    """Issue 30: a note the previous run persisted must not outlive a restart while space is back."""
    conn = LoopConn()
    monkeypatch.setattr(main.psycopg, "connect", lambda *a, **k: conn)
    monkeypatch.setattr(main, "run_once", lambda *a, **k: 0)
    monkeypatch.setattr(main.shutil, "disk_usage", free_bytes(main.LOW_DISK_FLOOR * 2))
    monkeypatch.setattr(sys, "argv", ["main", "--once"])
    for k in ("BD_DB_DSN", "BD_WORKER_ID", "BD_BASE_URL", "BD_WORKER_SECRET"):
        monkeypatch.setenv(k, "x")
    main.main()
    assert notes(conn) == [(None,)]


def test_the_loop_resumes_claiming_once_space_returns(monkeypatch):
    conn, claimed, sleeps = LoopConn(), [], []
    free = iter([main.LOW_DISK_FLOOR - 1, main.LOW_DISK_FLOOR * 2])
    monkeypatch.setattr(main.psycopg, "connect", lambda *a, **k: conn)
    monkeypatch.setattr(main.shutil, "disk_usage", lambda path: type("Usage", (), {"free": next(free)})())
    monkeypatch.setattr(main, "run_once", lambda *a, **k: claimed.append(1) or 0)

    def stop(seconds):
        sleeps.append(seconds)
        if len(sleeps) >= 2:
            raise Done
    monkeypatch.setattr(main.time, "sleep", stop)
    monkeypatch.setattr(sys, "argv", ["main"])
    for k in ("BD_DB_DSN", "BD_WORKER_ID", "BD_BASE_URL", "BD_WORKER_SECRET"):
        monkeypatch.setenv(k, "x")
    with pytest.raises(Done):
        main.main()
    assert claimed == [1]
    assert notes(conn) == [("low_disk",), (None,)]


def test_heartbeat_is_stopped_before_the_result_is_written(monkeypatch):
    stopped = []
    class H:
        lost = False
        def __init__(self, *a): self.stop = type("E", (), {"set": lambda s: stopped.append(True)})()
        def start(self): pass
    monkeypatch.setattr(main, "Heartbeat", H)
    monkeypatch.setattr(main, "parse", lambda *a: {"status": "ok", "pages": ["texto"]})
    seen = []
    class Conn(FakeConn):
        def execute(self, sql, params=()):
            if "write_result" in sql:
                seen.append(list(stopped))
            return super().execute(sql, params)
    assert run(Conn(), FakeApi()) == "indexed"
    assert seen == [[True]]
