# SPDX-License-Identifier: AGPL-3.0-or-later
"""The supervisor/parser protocol: files in a shared directory, one child per job, process group killed on timeout."""
import json
import os
import stat
import sys
import tempfile
import threading
import time

import pytest

import jobbox


def child(code):
    """A child command; the request path arrives as argv[1], the result path as argv[2]."""
    return [sys.executable, "-c", code]


ECHO = "import json,sys; r=json.load(open(sys.argv[1])); json.dump({'status':'ok','pages':['x']*r['n']}, open(sys.argv[2],'w'))"
SEES_IN = "import json,os,sys; json.dump({'status':'ok','pages':sorted(os.listdir(os.path.dirname(sys.argv[1])))}, open(sys.argv[2],'w'))"   # what the parser can see in in/ while the job runs
TOO_LARGE = {"status": "error", "reason": "too_large", "detail": "answer too large"}   # what both readers answer for a result over RESULT_MAX (issue 122)


@pytest.fixture
def work(tmp_path):
    jobbox.prepare(str(tmp_path))
    return str(tmp_path)


def serve_in_thread(work, cmd):
    t = threading.Thread(target=lambda: jobbox.serve_once(work, cmd, wait=5), daemon=True)
    t.start()
    return t


def finishes_within(fn, seconds):
    """Runs fn in a daemon thread and returns its result; fails when it is still running after `seconds`."""
    box = {}

    def run():
        try:
            box["value"] = fn()
        except BaseException as e:
            box["error"] = e
    t = threading.Thread(target=run, daemon=True)
    t.start()
    t.join(seconds)
    assert not t.is_alive(), f"still running after {seconds} s"
    if "error" in box:
        raise box["error"]
    return box.get("value")


def test_roundtrip_returns_the_childs_result(work, tmp_path):
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    serve_in_thread(work, child(ECHO))
    out = jobbox.submit(work, "j1", str(src), {"kind": "pdf", "n": 3}, timeout=10)
    assert out == {"status": "ok", "pages": ["x", "x", "x"]}
    assert not os.listdir(os.path.join(work, "in")), "input and request are removed after the job"


def test_leftovers_of_other_ids_do_not_survive_a_submission(work, tmp_path):
    """Issue 95: a killed worker or parser leaves files under other ids in the volume. A submission starts and ends
    with empty in/ and out/, so the volume holds only the file being parsed (ADR-0011 addendum)."""
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    for path in ("in/other.bin", "out/other.json", "out/other.json.tmp", "out/other.json.tmp.err"):
        open(os.path.join(work, path), "wb").write(b"x")
    serve_in_thread(work, child(SEES_IN))
    out = jobbox.submit(work, "j32", str(src), {"kind": "pdf"}, timeout=10)
    assert out == {"status": "ok", "pages": ["j32.bin", "j32.req.json"]}, "while the job runs, in/ holds only its own files"
    assert os.listdir(os.path.join(work, "in")) == [] and os.listdir(os.path.join(work, "out")) == [], \
        "a submission empties both directories around itself, whatever the ids"


def hanging_child(marker, first=""):
    """A child that runs `first`, leaves a grandchild rewriting `marker` every 0.1 s, then hangs."""
    return child("import subprocess,sys,time;" + first +
                 f"subprocess.Popen([sys.executable,'-c','import time,pathlib;\\nwhile True:\\n pathlib.Path(r\"{marker}\").write_text(str(time.time()));time.sleep(0.1)']);"
                 "time.sleep(60)")


def assert_group_killed(marker):
    time.sleep(0.5)
    before = marker.read_text() if marker.exists() else None
    time.sleep(0.5)
    assert (marker.read_text() if marker.exists() else None) == before, "the grandchild stopped writing: group was killed"


def test_timeout_kills_the_whole_process_group(work, tmp_path):
    marker = tmp_path / "grandchild.alive"
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    serve_in_thread(work, hanging_child(marker))
    out = jobbox.submit(work, "j2", str(src), {"kind": "pdf"}, timeout=1)
    assert out == {"status": "error", "reason": "timeout"}
    assert_group_killed(marker)


def test_child_crash_is_reported_not_raised(work, tmp_path):
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    serve_in_thread(work, child("import os; os._exit(9)"))
    out = jobbox.submit(work, "j3", str(src), {"kind": "pdf"}, timeout=10)
    assert out["status"] == "error" and out["reason"] == "ocr_failed" and "exited 9" in out["detail"]


def test_child_stderr_tail_is_returned_for_the_log(work, tmp_path, monkeypatch):
    monkeypatch.setenv("BD_DEBUG_PARSER", "1")                  # the tail is a debugging aid only (A-SEC-5)
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    serve_in_thread(work, child("import sys; sys.stderr.write('boom: bad thing'); sys.exit(3)"))
    out = jobbox.submit(work, "j5", str(src), {"kind": "pdf"}, timeout=10)
    assert "boom: bad thing" in out["detail"]


def test_no_server_means_unavailable(work, tmp_path):
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    for suffix in (".json.tmp", ".json.tmp.err", ".json.tmp.extra"):      # staging files a killed parser left (issue 95)
        open(os.path.join(work, "out", "j4" + suffix), "wb").write(b"x")
    with pytest.raises(jobbox.ParserUnavailable):
        jobbox.submit(work, "j4", str(src), {"kind": "pdf"}, timeout=1, grace=1)
    assert not os.listdir(os.path.join(work, "out")), "a give-up empties out/: no staging file of this id survives"


def test_job_ids_cannot_escape_the_work_directory(work, tmp_path):
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    with pytest.raises(ValueError):
        jobbox.submit(work, "../evil", str(src), {"kind": "pdf"}, timeout=1)


def test_a_handled_request_is_not_run_a_second_time(work, tmp_path):
    runs = tmp_path / "runs"
    code = f"import json,sys; {counter(runs)}; json.dump({{'status':'ok','pages':[]}}, open(sys.argv[2],'w'))"
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    jobbox.prepare(work)
    # hand-place a request the way submit does, then let the parser loop run twice before the supervisor cleans up
    import shutil
    shutil.copyfile(src, os.path.join(work, "in", "j9.bin"))
    json.dump({"kind": "pdf", "input": "x", "timeout": 5}, open(os.path.join(work, "in", "j9.req.json"), "w"))
    assert jobbox.serve_once(work, child(code), wait=1) is True
    assert jobbox.serve_once(work, child(code), wait=0.3) is False
    assert runs.read_text() == "x"


def test_a_stale_result_with_the_same_id_is_not_mistaken_for_the_answer(work, tmp_path):
    jobbox.prepare(work)
    json.dump({"status": "error", "reason": "ocr_failed"}, open(os.path.join(work, "out", "j10.json"), "w"))
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    serve_in_thread(work, child(ECHO))
    out = jobbox.submit(work, "j10", str(src), {"kind": "pdf", "n": 1}, timeout=10)
    assert out == {"status": "ok", "pages": ["x"]}


# ---------- S2 review fixes: the parser must outlive any request ----------
def write_req(work, job_id, body):
    jobbox.prepare(work)
    open(os.path.join(work, "in", f"{job_id}.req.json"), "w").write(body)


def counter(path):
    """Child code that marks one run; the test asserts the child ran exactly once."""
    return f"open(r'{path}','a').write('x')"


@pytest.mark.parametrize("body", ["not json", "[]", '{"timeout": "soon"}', '{"timeout": -5}', '{"timeout": 99999}', ""])
def test_a_malformed_request_gets_an_error_answer_and_does_not_raise(work, body):
    write_req(work, "bad1", body)
    assert jobbox.serve_once(work, child(ECHO), wait=1) is True
    ans = json.load(open(os.path.join(work, "out", "bad1.json")))
    assert ans["status"] == "error" and ans["reason"] == "internal"
    assert not os.listdir(os.path.join(work, "in")), "the bad request is removed, so a restart does not crash again"


def test_a_request_that_vanishes_before_it_is_read_is_skipped(work, monkeypatch):
    write_req(work, "gone", '{"timeout": 5}')
    real = os.open

    def flaky(path, *a, **k):
        if str(path).endswith("gone.req.json"):
            os.unlink(path)
        return real(path, *a, **k)
    monkeypatch.setattr(os, "open", flaky)
    assert jobbox.serve_once(work, child(ECHO), wait=0.5) is False      # must not raise
    assert not os.listdir(os.path.join(work, "out"))


def test_the_result_is_published_after_the_request_files_are_gone(work, tmp_path):
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    seen = {}

    def watcher():
        res = os.path.join(work, "out", "j20.json")
        while not os.path.exists(res):
            time.sleep(0.005)
        seen["in_dir"] = os.listdir(os.path.join(work, "in"))

    threading.Thread(target=watcher, daemon=True).start()
    serve_in_thread(work, child(ECHO))
    jobbox.submit(work, "j20", str(src), {"kind": "pdf", "n": 1}, timeout=10)
    assert seen["in_dir"] == []


def test_purge_removes_leftovers_from_a_previous_life(work, tmp_path):
    """Whatever a previous life left: files, non-empty directories in `in/` and `out/`, a directory tree with no
    permission bits, and a symlink to a directory outside the volume, removed as a link. `purge` empties both
    directories (issue 97)."""
    outside = tmp_path / "elsewhere"
    outside.mkdir()
    (outside / "keep.txt").write_text("kept")
    open(os.path.join(work, "in", "old.req.json"), "w").write("{}")
    os.mkdir(os.path.join(work, "in", "old.bin"))
    open(os.path.join(work, "in", "old.bin", "page.png"), "w").write("x")
    # umask 0o777: the previous life's child planted a tree a plain rmtree cannot list as the image's non-root uid
    os.makedirs(os.path.join(work, "in", "old2.bin", "sub"))
    os.chmod(os.path.join(work, "in", "old2.bin", "sub"), 0)
    os.chmod(os.path.join(work, "in", "old2.bin"), 0)
    os.makedirs(os.path.join(work, "out", "old.json.tmp"))
    open(os.path.join(work, "out", "old.json.tmp", "left.txt"), "w").write("x")
    os.symlink(outside, os.path.join(work, "out", "old.json"))
    jobbox.purge(work)
    assert os.listdir(os.path.join(work, "in")) == [] and os.listdir(os.path.join(work, "out")) == []
    assert (outside / "keep.txt").read_text() == "kept", "the symlink is removed, never the directory it points to"


@pytest.mark.parametrize("cmd,data", [
    (child("import json,sys; json.dump({'status':'ok','pages':['x'*1000]}, open(sys.argv[2],'w'))"), b"%PDF"),
    (jobbox.DEFAULT_CHILD, ("información " * 20).encode()),     # 260 bytes of text: over the cap before any escaping
], ids=["synthetic", "text-file"])
def test_an_oversized_result_is_refused_not_loaded(work, tmp_path, monkeypatch, cmd, data):
    monkeypatch.setattr(jobbox, "RESULT_MAX", 100)
    src = tmp_path / "src.bin"
    src.write_bytes(data)
    serve_in_thread(work, cmd)
    out = jobbox.submit(work, "j21", str(src), {"kind": "file"}, timeout=10)
    assert out == TOO_LARGE


# ---------- issue 122: an answer the child cannot finish writing ends as too_large ----------
def test_a_result_cut_off_at_the_childs_file_size_limit_is_too_large(work, tmp_path, monkeypatch):
    """Issue 122: a text file under the input cap can still JSON-encode past the child's RLIMIT_FSIZE (json.dump's
    default ensure_ascii writes every non-ASCII character as a 6-byte \\uXXXX escape), so the write dies with EFBIG
    and the result stops at exactly CHILD_FSIZE. run_child reads that size as too_large on the first attempt
    instead of failing to parse the truncated JSON and reporting the retryable ocr_failed, which the supervisor
    would answer by downloading and parsing the file five times."""
    monkeypatch.setattr(jobbox, "CHILD_FSIZE", 1024 * 1024)
    monkeypatch.setattr(jobbox, "RESULT_MAX", 512 * 1024)     # below CHILD_FSIZE: the cut-off result is over the cap
    src = tmp_path / "tilde.txt"
    src.write_bytes(b"\xf1" * 200_000)      # ñ in Windows-1252: 200k chars, ~1.2 MB once escaped into JSON
    serve_in_thread(work, jobbox.DEFAULT_CHILD)
    out = jobbox.submit(work, "j122", str(src), {"kind": "file"}, timeout=30)
    assert out == TOO_LARGE


def test_a_result_over_result_max_is_never_loaded_by_the_parser(tmp_path, monkeypatch):
    """Issue 96: run_child refuses a result over RESULT_MAX before reading it, so the daemon never loads an
    over-cap answer into memory, whatever the child wrote."""
    monkeypatch.setattr(jobbox, "RESULT_MAX", 100)
    out = jobbox.run_child(child("import json,sys; json.dump({'status':'ok','pages':['x'*1000]}, open(sys.argv[2],'w'))"),
                           str(tmp_path / "req.json"), str(tmp_path / "res.json"), timeout=10)
    assert out == TOO_LARGE


@pytest.mark.parametrize("over", [0, 1], ids=["at-result-max", "one-byte-over"])
def test_run_child_delivers_the_answer_at_result_max_and_refuses_one_byte_over(tmp_path, monkeypatch, over):
    """The size rule's edge, on the parser side of it: a result of exactly RESULT_MAX is the child's answer and
    is loaded; one byte more is too_large, refused without being loaded."""
    monkeypatch.setattr(jobbox, "RESULT_MAX", 100)
    answer = json.dumps({"status": "ok", "pages": ["x"]})
    body = answer + " " * (100 + over - len(answer))       # trailing spaces: still JSON, for an exact file size
    code = "import sys; open(sys.argv[2], 'w').write(%r)" % body
    out = jobbox.run_child(child(code), str(tmp_path / "req.json"), str(tmp_path / "res.json"), timeout=10)
    if over:
        assert out == TOO_LARGE
    else:
        assert out == {"status": "ok", "pages": ["x"]}


def test_a_non_json_result_under_the_cap_stays_ocr_failed(tmp_path):
    """A result that is under the cap but not JSON keeps the crash path (issue 122): ocr_failed with the child's
    exit code, so an answer unreadable for any other reason stays retryable."""
    code = "import sys; open(sys.argv[2], 'w').write('{\"pages\": ['); sys.exit(0)"
    out = jobbox.run_child(child(code), str(tmp_path / "req.json"), str(tmp_path / "res.json"), timeout=10)
    assert out == {"status": "error", "reason": "ocr_failed", "detail": "child exited 0"}


def test_result_max_stays_below_child_fsize():
    """The invariant the rule rests on (issue 122): RESULT_MAX < CHILD_FSIZE, so a result the child cut off at
    its file-size limit can never fit under the cap."""
    assert jobbox.RESULT_MAX < jobbox.CHILD_FSIZE


def test_a_symlinked_result_is_not_followed(work, tmp_path):
    secret = tmp_path / "secret.json"
    secret.write_text('{"status":"ok","pages":["LEAK"]}')
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    # The child plants both links during its run: submit clears the staging name before the request is published.
    code = ("import os,sys; os.symlink(%r, sys.argv[2]); os.symlink(%r, sys.argv[2][:-4] + '.final')"
            % (str(secret), str(secret)))
    serve_in_thread(work, child(code))
    out = jobbox.submit(work, "j22", str(src), {"kind": "pdf"}, timeout=10)
    assert "LEAK" not in json.dumps(out)
    assert secret.read_text() == '{"status":"ok","pages":["LEAK"]}'


def test_only_the_tail_of_a_flooded_stderr_is_read(work, tmp_path, monkeypatch):
    monkeypatch.setenv("BD_DEBUG_PARSER", "1")
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    serve_in_thread(work, child("import sys; sys.stderr.write('A'*5_000_000 + 'THE-END'); sys.exit(2)"))
    out = jobbox.submit(work, "j23", str(src), {"kind": "pdf"}, timeout=20)
    assert out["detail"].endswith("THE-END") and len(out["detail"]) <= 400


def test_job_ids_with_a_trailing_newline_are_refused(work, tmp_path):
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    with pytest.raises(ValueError):
        jobbox.submit(work, "ok\n", str(src), {"kind": "pdf"}, timeout=1)


# ---------- issue 46: the child extends its own budget through a sidecar next to its result ----------
@pytest.mark.parametrize("sidecar,budget", [
    (None, 5), ("", 5), ("abc", 5), ("-5", 5), ("9" * 16, jobbox.MAX_TIMEOUT),
    ("symlink", 5), ("directory", 5), ("fifo", 5),
], ids=["missing", "empty", "not-a-number", "negative", "huge", "symlink", "directory", "fifo"])
def test_a_bad_extension_never_shrinks_blocks_or_overflows_the_budget(tmp_path, sidecar, budget):
    res = str(tmp_path / "j.json.tmp")
    side = res + ".extra"
    if sidecar == "symlink":
        (tmp_path / "elsewhere").write_text("300")
        os.symlink(tmp_path / "elsewhere", side)
    elif sidecar == "directory":
        os.mkdir(side)
    elif sidecar == "fifo":
        os.mkfifo(side)                     # no writer: a blocking open would hang the daemon or the supervisor
    elif sidecar is not None:
        open(side, "w").write(sidecar)
    got = []
    t = threading.Thread(target=lambda: got.append(jobbox.granted(5, res)), daemon=True)
    t.start()
    t.join(2)
    assert got == [budget]


def test_a_hung_child_is_killed_when_its_extended_budget_runs_out(work, tmp_path):
    marker = tmp_path / "grandchild.alive"
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    serve_in_thread(work, hanging_child(marker, first="open(sys.argv[2] + '.extra', 'w').write('2');"))
    start = time.monotonic()
    out = jobbox.submit(work, "j30", str(src), {"kind": "pdf"}, timeout=1)
    took = time.monotonic() - start
    assert out == {"status": "error", "reason": "timeout"}
    assert 2.5 <= took < 5, took                 # killed at base 1 s + the 2 s it announced, not at the base alone
    assert_group_killed(marker)


def test_a_dropped_request_is_given_up_on_within_its_extended_budget(work, tmp_path):
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")

    def parser_that_restarts():
        time.sleep(0.3)
        jobbox.announce(os.path.join(work, "out", "j31.json.tmp"), 2)      # the child counted its OCR'd pages ...
        time.sleep(0.3)
        jobbox.purge(work)                                                  # ... then the parser restarted
    threading.Thread(target=parser_that_restarts, daemon=True).start()
    start = time.monotonic()
    with pytest.raises(jobbox.ParserUnavailable):
        jobbox.submit(work, "j31", str(src), {"kind": "pdf"}, timeout=1, grace=1)
    took = time.monotonic() - start
    assert 3 <= took < 5, took                   # base 1 s + 2 s announced + 1 s grace, kept after the purge


# ---------- work-volume entries are opened only as regular files ----------
def test_a_fifo_at_the_answer_path_is_refused(work, tmp_path):
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    serve_in_thread(work, child("import os,sys,time; os.mkfifo(sys.argv[2][:-4]); time.sleep(1)"))
    out = finishes_within(lambda: jobbox.submit(work, "j24", str(src), {"kind": "pdf"}, timeout=2, grace=1), 5)
    assert out == {"status": "error", "reason": "ocr_failed", "detail": "answer is not a regular file"}


def test_a_fifo_at_the_childs_answer_path_gives_an_error_result(work, tmp_path):
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    t = serve_in_thread(work, child("import os,sys; os.mkfifo(sys.argv[2])"))
    out = finishes_within(lambda: jobbox.submit(work, "j25", str(src), {"kind": "pdf"}, timeout=2, grace=1), 5)
    assert out["status"] == "error" and out["reason"] == "ocr_failed"
    t.join(3)
    assert not t.is_alive(), "the parser finished the request and can serve the next one"


def test_an_entry_at_the_answer_staging_name_is_replaced(work, tmp_path):
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    t = serve_in_thread(work, child("import json,os,sys; os.mkfifo(sys.argv[2][:-4] + '.final');"
                                    "json.dump({'status':'ok','pages':['x']}, open(sys.argv[2],'w'))"))
    out = finishes_within(lambda: jobbox.submit(work, "j26", str(src), {"kind": "pdf"}, timeout=2, grace=1), 5)
    assert out == {"status": "ok", "pages": ["x"]}
    t.join(3)
    assert not t.is_alive(), "the parser finished the request and can serve the next one"


@pytest.mark.parametrize("entry", ["fifo", "directory"])
def test_an_entry_at_the_stderr_name_is_replaced(work, tmp_path, entry):
    """The child's stderr name is unlinked before the file is created, whatever entry sits there: a leftover
    directory made every later pass raise before the child started (issue 97)."""
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    errp = os.path.join(work, "out", "j27.json.tmp.err")
    if entry == "fifo":
        os.mkfifo(errp)
    else:
        os.mkdir(errp)
    t = serve_in_thread(work, child(ECHO))
    out = finishes_within(lambda: jobbox.submit(work, "j27", str(src), {"kind": "pdf", "n": 1}, timeout=2, grace=1), 5)
    assert out == {"status": "ok", "pages": ["x"]}
    t.join(3)
    assert not t.is_alive(), "the parser finished the request and can serve the next one"


def test_the_debug_stderr_tail_reads_only_a_regular_file(work, tmp_path, monkeypatch):
    monkeypatch.setenv("BD_DEBUG_PARSER", "1")
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")
    t = serve_in_thread(work, child("import os,sys; os.unlink(sys.argv[2] + '.err'); os.mkfifo(sys.argv[2] + '.err'); sys.exit(3)"))
    out = finishes_within(lambda: jobbox.submit(work, "j28", str(src), {"kind": "pdf"}, timeout=2, grace=1), 5)
    assert out == {"status": "error", "reason": "ocr_failed", "detail": "child exited 3"}
    t.join(3)
    assert not t.is_alive(), "the parser finished the request and can serve the next one"


def test_a_fifo_in_the_request_directory_gets_an_error_answer(work):
    os.mkfifo(os.path.join(work, "in", "a0.req.json"))
    assert finishes_within(lambda: jobbox.serve_once(work, child(ECHO), wait=1), 5) is True
    assert not os.listdir(os.path.join(work, "in"))
    ans = json.load(open(os.path.join(work, "out", "a0.json")))
    assert ans["status"] == "error" and ans["reason"] == "internal"


# ---------- issue 97: a directory left at a cleanup name never blocks the answer ----------
# a mode-000 tree that also holds a symlink: TARGET is filled per case with the directory the link points at
TREE_WITH_LINK = ("os.mkdir(sys.argv[2]); os.mkdir(sys.argv[2] + '/sub'); os.symlink(TARGET, sys.argv[2] + '/sub/link');"
                  "os.chmod(sys.argv[2] + '/sub', 0); os.chmod(sys.argv[2], 0)")


@pytest.mark.parametrize("planted,target_owner", [
    ("os.mkdir(sys.argv[2])", None),
    ("os.unlink(sys.argv[2] + '.err'); os.mkdir(sys.argv[2] + '.err')", None),
    ("os.mkdir(sys.argv[2] + '.extra')", None),
    # umask 0o777: a tree even its owner cannot list, so a plain rmtree fails under the image's non-root uid
    ("os.mkdir(sys.argv[2]); os.mkdir(sys.argv[2] + '/sub'); os.chmod(sys.argv[2] + '/sub', 0); os.chmod(sys.argv[2], 0)", None),
    # the tree above with a symlink to a directory outside the volume that this uid owns: os.walk lists the
    # link among the dirs and os.chmod follows it, so the denied-bits pass must skip the link
    (TREE_WITH_LINK, "uid-owned"),
    # the same tree with the link at a foreign-owned directory (the image's root): a chmod through the link
    # raises, so only the pass skipping links keeps serve_once answering
    (TREE_WITH_LINK, "foreign"),
], ids=["result", "stderr-sidecar", "budget-sidecar", "mode-000-tree",
        "mode-000-tree-owned-link", "mode-000-tree-foreign-link"])
def test_a_directory_at_a_cleanup_name_still_answers_the_request(work, tmp_path, planted, target_owner):
    """A compromised child can leave a directory where cleanup expects a file — even one whose permission bits deny
    the owner, since the child runs under the parser's own uid, and even one holding a symlink to a directory
    outside the volume, uid-owned or foreign: the pass that clears the denied bits skips the link, so the target
    keeps its mode. The request is answered once with an error, the request files are removed, and the work
    volume holds only the answer (issue 97)."""
    target = mode_before = None
    if target_owner:                   # a directory no cleanup name reaches: a sibling of in/ and out/
        if target_owner == "uid-owned":
            target = str(tmp_path / "elsewhere")
            os.mkdir(target)
            os.chmod(target, 0o500)    # the mode the denied-bits pass must not widen
        else:                          # the image's root directory: foreign-owned for the parser's uid 10001
            target = "/"
        mode_before = stat.S_IMODE(os.stat(target).st_mode)
        planted = planted.replace("TARGET", repr(target))
    runs = tmp_path / "runs"
    open(os.path.join(work, "in", "j97.bin"), "wb").write(b"%PDF")
    json.dump({"kind": "pdf", "input": "x", "timeout": 5}, open(os.path.join(work, "in", "j97.req.json"), "w"))
    code = f"import os,sys; {counter(runs)}; {planted}"
    assert jobbox.serve_once(work, child(code), wait=1) is True, "a bad entry never raises past serve_once"
    assert jobbox.serve_once(work, child(code), wait=0.3) is False, "the request is gone: the child never reruns"
    ans = json.load(open(os.path.join(work, "out", "j97.json")))
    assert ans["status"] == "error" and ans["reason"] == "ocr_failed"
    assert os.listdir(os.path.join(work, "in")) == [], "the request and input are removed"
    assert os.listdir(os.path.join(work, "out")) == ["j97.json"], "the directory the child left goes with the staging files"
    assert runs.read_text() == "x", "the child ran exactly once"
    if target:
        assert stat.S_IMODE(os.stat(target).st_mode) == mode_before, \
            "the symlink's target outside the volume keeps its mode"


def test_a_directory_at_the_answer_name_is_refused_and_removed(work, tmp_path):
    """A directory at out/<id>.json appearing while the request is pending is read as a failed answer, and the
    submission's cleanup removes it, so the next job starts from an empty work volume (issue 97). The squatter
    thread stands in for the compromised child that leaves it there."""
    src = tmp_path / "a.pdf"
    src.write_bytes(b"%PDF")

    def squatter():
        req = os.path.join(work, "in", "j97.req.json")
        while not os.path.exists(req):              # the request is pending: the child had its turn
            time.sleep(0.01)
        os.mkdir(os.path.join(work, "out", "j97.json"))

    threading.Thread(target=squatter, daemon=True).start()
    out = jobbox.submit(work, "j97", str(src), {"kind": "pdf"}, timeout=2, grace=1)
    assert out["status"] == "error" and out["reason"] == "ocr_failed"
    assert os.listdir(os.path.join(work, "in")) == [] and os.listdir(os.path.join(work, "out")) == []


# ---------- a child's temp files never outlive it ----------
@pytest.fixture
def temp_root(tmp_path, monkeypatch):
    """Stands in for the parser's /tmp tmpfs: the daemon's and the children's default temp directory."""
    root = tmp_path / "root"
    root.mkdir()
    monkeypatch.setattr(tempfile, "tempdir", str(root))
    monkeypatch.setenv("TMPDIR", str(root))
    return root


def test_a_timed_out_child_leaves_no_temp_files(temp_root, tmp_path):
    witness = tmp_path / "witness.json"
    code = ("import json,os,subprocess,sys,tempfile,time;"
            "d=tempfile.mkdtemp(); open(os.path.join(d,'page.png'),'w').write('x');"
            "f=tempfile.mkstemp()[1];"
            "g=subprocess.run([sys.executable,'-c','import tempfile; print(tempfile.mkdtemp())'],"
            "capture_output=True,text=True).stdout.strip();"
            f"open(r'{witness}','w').write(json.dumps([d,f,g]));"
            "time.sleep(60)")
    out = jobbox.run_child(child(code), str(tmp_path / "req.json"), str(tmp_path / "res.json"), timeout=2)
    assert out == {"status": "error", "reason": "timeout"}
    left = json.loads(witness.read_text())
    assert len(left) == 3, "the child created its temp files before it was killed"
    assert [p for p in left if os.path.lexists(p)] == []
    assert list(temp_root.iterdir()) == []


def test_a_child_that_exits_leaves_no_temp_files_and_its_answer_is_delivered(temp_root, tmp_path):
    code = ("import json,os,sys,tempfile;"
            "tempfile.mkstemp();"
            "d=tempfile.mkdtemp(); open(os.path.join(d,'page.pdf'),'w').write('x');"
            "os.chmod(d,0o500);"   # a read-only directory defeats a plain rmtree under the image's non-root uid 10001
            "json.dump({'status':'ok','pages':['x']}, open(sys.argv[2],'w'))")
    out = jobbox.run_child(child(code), str(tmp_path / "req.json"), str(tmp_path / "res.json"), timeout=10)
    assert out == {"status": "ok", "pages": ["x"]}
    assert list(temp_root.iterdir()) == []


def test_cleanup_spares_other_requests_and_the_heartbeat(work, temp_root):
    ready = temp_root / "ready"
    ready.touch()
    inbox = os.path.join(work, "in")
    for job_id in ("a1", "b2"):                          # b2 sorts after a1: it stays pending
        open(os.path.join(inbox, f"{job_id}.bin"), "wb").write(b"%PDF")
        write_req(work, job_id, '{"timeout": 10}')
    code = ("import json,os,sys,tempfile; t=tempfile.gettempdir();"
            f"os.symlink(r'{ready}', os.path.join(t,'ready-link')); os.symlink(r'{inbox}', os.path.join(t,'in-link'));"
            "json.dump({'status':'ok','pages':['x']}, open(sys.argv[2],'w'))")
    assert jobbox.serve_once(work, child(code), wait=0) is True
    assert ready.exists()
    assert os.path.exists(os.path.join(inbox, "b2.bin")) and os.path.exists(os.path.join(inbox, "b2.req.json"))
    assert json.load(open(os.path.join(work, "out", "a1.json"))) == {"status": "ok", "pages": ["x"]}
    assert sorted(os.listdir(temp_root)) == ["ready"]


# ---------- issue 99: the parser stays healthy while a long parse runs ----------
def test_the_liveness_signal_fires_while_a_child_runs(work, tmp_path):
    """Issue 99: the health file is refreshed while a long parse runs, from the budget poll that watches the
    child, so the parser container stays healthy through a parse of any budget and a wedged loop still goes
    unhealthy. The child runs 4 s; the ready file, touched only through the liveness callback, never gets older
    than 2 s while it runs."""
    ready = tmp_path / "ready"          # stands in for /tmp/ready: parserd owns the real path, jobbox only calls back
    ready.touch()
    write_req(work, "j99", '{"timeout": 10}')
    ages = []
    stop = threading.Event()

    def watcher():
        while not stop.is_set():
            ages.append(time.time() - ready.stat().st_mtime)
            time.sleep(0.1)

    threading.Thread(target=watcher, daemon=True).start()
    code = "import json,sys,time; time.sleep(4); json.dump({'status':'ok','pages':['x']}, open(sys.argv[2],'w'))"
    try:
        assert jobbox.serve_once(work, child(code), wait=1, alive=ready.touch) is True
    finally:
        stop.set()
    assert ages, "the watcher sampled the ready file while the child ran"
    assert max(ages) < 2, f"the ready file went stale during the parse: oldest {max(ages):.1f} s"
    assert json.load(open(os.path.join(work, "out", "j99.json"))) == {"status": "ok", "pages": ["x"]}
