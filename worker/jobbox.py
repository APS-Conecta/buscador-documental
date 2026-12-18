# SPDX-License-Identifier: AGPL-3.0-or-later
"""Supervisor <-> parser protocol over a shared directory (ADR-0011).

The supervisor copies the input to <work>/in/<id>.bin and writes <work>/in/<id>.req.json; the parser container runs
`serve_once` in a loop, starts one child per request in its own session with a private TMPDIR, and writes
<work>/out/<id>.json. The parser has no network and no secrets; the files are the whole interface. The child gets
(request path, result path) as argv, and may write <result>.extra: the extra seconds it needs beyond the request's base
budget (`announce`, `granted`).

Both sides treat the other as untrusted: the parser survives any malformed request (it answers with an error and removes
the file), and every answer is read only through a non-following, regular-file-only, size-capped open."""
import json
import os
import re
import resource
import shutil
import signal
import stat
import subprocess
import sys
import tempfile
import time
import traceback

ID_RE = re.compile(r"[A-Za-z0-9_-]{1,64}")
DEFAULT_CHILD = [sys.executable, os.path.join(os.path.dirname(os.path.abspath(__file__)), "parse_job.py")]
RESULT_MAX = 96 * 1024 * 1024        # a 64 MB page payload plus overhead; a bigger answer means the file's text is too large to index
ERR_TAIL = 400
CHILD_FSIZE = 512 * 1024 * 1024      # no child writes a file bigger than this (stderr floods, runaway temp files)
MAX_TIMEOUT = 3600


def where(exc_info):
    """Exception class and the place it was raised: enough to debug, and no message (messages can hold document text).
    Both entry points (`parserd`, `main`) import jobbox already; the parser container must not import `main`, which
    pulls the app client and its dependencies into the network-less, secret-less parser container."""
    kind, _value, tb = exc_info
    frames = traceback.extract_tb(tb) if tb else []
    place = f"{os.path.basename(frames[-1].filename)}:{frames[-1].lineno}" if frames else "?"
    return f"{kind.__name__} at {place}"


class ParserUnavailable(Exception):
    """No result appeared in time: the parser container is down or stuck."""


def prepare(work: str) -> None:
    for d in ("in", "out"):
        os.makedirs(os.path.join(work, d), exist_ok=True)


def purge(work: str) -> None:
    """Empties `in/` and `out/`. Parser start-up: whatever is in the work directory belongs to a previous life and
    its jobs were abandoned. `submit`: the same emptying bounds every submission (ADR-0011 addendum), so the shared
    work volume holds only the file being parsed."""
    prepare(work)
    for d in ("in", "out"):
        for name in os.listdir(os.path.join(work, d)):
            try:
                _unlink(os.path.join(work, d, name))
            except OSError:
                pass


def _check_id(job_id: str) -> str:
    if not ID_RE.fullmatch(job_id):
        raise ValueError("bad job id")
    return job_id


def _unlink(*paths: str) -> None:
    """The one removal rule for the work volume: whatever entry is at a name goes — a regular file, the link itself,
    a FIFO, or a directory tree — without following symlinks: `os.lstat` decides the type, `shutil.rmtree` refuses a
    symlink and never follows one inside the tree. A name that is already gone is fine; any other error propagates."""
    for p in paths:
        try:
            if stat.S_ISDIR(os.lstat(p).st_mode):
                _rmtree(p)
            else:
                os.unlink(p)
        except FileNotFoundError:
            pass


def _rmtree(p: str) -> None:
    """`shutil.rmtree` for a tree this uid owns: the tree's planter — a child of this parser — runs under the same
    uid, so it can leave directories carrying no permission bits (umask 0o777), which a plain rmtree cannot even
    list under the image's non-root uid 10001. Each real directory gets the owner's rwx back, top down, and the
    removal is retried; a tree holding a real directory this uid does not own fails as a plain rmtree would.
    A symlink to a directory lands in `os.walk`'s `dirs` too, and `os.chmod` follows a link, so the pass skips
    links: `shutil.rmtree` removes the link itself, its target outside the tree keeps its mode, and a
    foreign-owned target cannot stop the removal."""
    try:
        shutil.rmtree(p)
    except PermissionError:
        os.chmod(p, 0o700)
        for root, dirs, _ in os.walk(p):
            for name in dirs:
                if not os.path.islink(os.path.join(root, name)):
                    os.chmod(os.path.join(root, name), 0o700)
        shutil.rmtree(p)


def _create(path: str, mode: str = "w"):
    """Unlinks the name, then creates the file exclusively without following symlinks."""
    _unlink(path)
    return os.fdopen(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600), mode)


def _open_regular(path: str):
    """Opens path for reading only if it is a regular file: no symlink is followed, and the type is checked on the
    descriptor, which is opened non-blocking. Errors from the open itself propagate unchanged."""
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    if not stat.S_ISREG(os.fstat(fd).st_mode):
        os.close(fd)
        raise OSError("not a regular file")
    return os.fdopen(fd, "rb")


def _oversized_answer(fh) -> dict | None:
    """The one size rule both readers apply before loading an answer (issue 122): the size on the already-open
    descriptor decides, and a result over RESULT_MAX is never read into memory on either side (issue 96) — an
    answer that does not fit is too large by definition. A result the child cut off at CHILD_FSIZE is over the cap
    (RESULT_MAX < CHILD_FSIZE), so a write that died with EFBIG ends as too_large on the parser side, instead of
    the retryable ocr_failed the truncated JSON would otherwise parse-fail into."""
    if os.fstat(fh.fileno()).st_size > RESULT_MAX:
        return {"status": "error", "reason": "too_large", "detail": "answer too large"}
    return None


def _read_answer(path: str) -> dict:
    """Opens only a regular file, without following symlinks, and refuses oversized files before loading them."""
    try:
        fh = _open_regular(path)
    except OSError:
        return {"status": "error", "reason": "ocr_failed", "detail": "answer is not a regular file"}
    with fh:
        refusal = _oversized_answer(fh)
        if refusal:
            return refusal
        try:
            return json.loads(fh.read(RESULT_MAX + 1))
        except (ValueError, RecursionError):
            return {"status": "error", "reason": "ocr_failed", "detail": "answer is not JSON"}


def _tmp_result(work: str, job_id: str) -> str:
    """Where the parser's child writes its result (and its budget sidecar) before the answer is published."""
    return os.path.join(work, "out", f"{job_id}.json.tmp")


def submit(work: str, job_id: str, src: str, request: dict, timeout: int, grace: int = 30) -> dict:
    """Copies src in, waits for the parser's answer. `in/` and `out/` are emptied before the input is copied and
    again after the answer is read or the parser is declared unavailable (ADR-0011 addendum): one volume per replica,
    one job at a time, and no hand-kept list of cleanup names to drift. `timeout` is the base per-file budget the
    parser enforces; the wait follows whatever extension the parser's child announced. `grace` is how long past the
    budget the supervisor waits before declaring the parser unavailable."""
    _check_id(job_id)
    purge(work)
    binp = os.path.join(work, "in", f"{job_id}.bin")
    req = os.path.join(work, "in", f"{job_id}.req.json")
    res = os.path.join(work, "out", f"{job_id}.json")
    tmp_res = _tmp_result(work, job_id)
    try:
        with open(src, "rb") as fin, _create(binp, "wb") as fout:
            shutil.copyfileobj(fin, fout, 1024 * 1024)
        tmp = req + ".tmp"
        with _create(tmp) as fh:
            json.dump({**request, "input": binp, "timeout": timeout}, fh)
        os.replace(tmp, req)                       # the parser only sees complete requests
        start, budget = time.monotonic(), timeout
        while time.monotonic() < start + budget + grace:
            if os.path.lexists(res):
                return _read_answer(res)
            budget = max(budget, granted(timeout, tmp_res))      # only grows: a restart's purge does not shorten it
            time.sleep(0.1)
        raise ParserUnavailable(job_id)
    finally:
        purge(work)      # the answer was read or the parser was declared unavailable: nothing of this job or older ones stays


def announce(res: str, seconds: int) -> None:
    """Child side: asks for `seconds` beyond the base budget, in a sidecar next to its result. Best effort: if the write
    fails (a full tmpfs) the file keeps its base budget and a timeout stays retryable."""
    try:
        with _create(res + ".extra") as fh:
            fh.write(str(int(seconds)))
    except OSError:
        pass


def granted(timeout: int, res: str) -> int:
    """The one budget rule: the base `timeout` plus the extra seconds the child announced next to `res`, at most
    MAX_TIMEOUT and never less than `timeout`. The sidecar is untrusted: anything but a regular file holding an integer
    grants nothing."""
    try:
        with _open_regular(res + ".extra") as fh:
            extra = int(fh.read(16))
    except (OSError, ValueError):
        return timeout
    return max(timeout, min(MAX_TIMEOUT, timeout + extra))


def _limits():
    resource.setrlimit(resource.RLIMIT_FSIZE, (CHILD_FSIZE, CHILD_FSIZE))
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))


def run_child(cmd: list, req: str, res: str, timeout: int, alive=None) -> dict:
    """Runs one child in its own session with a private TMPDIR, removed when it ends; when its budget runs out the whole
    group is killed. `timeout` is the base budget; the child may extend it through the sidecar (`announce`), and the
    extension is read every second. `alive`, when given, is called on every poll of that loop while the child runs: the
    parser's liveness signal, refreshed from the same loop that enforces the budget, so a long parse keeps the parser
    healthy and a wedged loop stops refreshing it."""
    errp = res + ".err"
    with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as scratch:   # a cleanup error never blocks the answer
        with _create(errp, "wb") as errf:
            p = subprocess.Popen(cmd + [req, res], start_new_session=True, stdin=subprocess.DEVNULL,
                                 stdout=subprocess.DEVNULL, stderr=errf, preexec_fn=_limits,
                                 env={**os.environ, "TMPDIR": scratch})
        start, budget = time.monotonic(), timeout
        try:
            while True:
                budget = max(budget, granted(timeout, res))
                if alive:
                    alive()                      # once a second while the child runs: the parser's liveness signal
                left = start + budget - time.monotonic()
                if left <= 0:
                    os.killpg(p.pid, signal.SIGKILL)
                    p.wait()
                    return {"status": "error", "reason": "timeout"}
                try:
                    p.wait(timeout=min(left, 1))
                    break
                except subprocess.TimeoutExpired:
                    pass
        finally:
            try:
                os.killpg(p.pid, signal.SIGKILL)   # stray grandchildren of a child that exited
            except ProcessLookupError:
                pass
    try:
        with _open_regular(res) as fh:
            refusal = _oversized_answer(fh)
            if refusal:
                return refusal
            return json.load(fh)
    except (OSError, ValueError, RecursionError):
        pass
    tail = ""
    if os.environ.get("BD_DEBUG_PARSER") == "1":
        try:
            with _open_regular(errp) as fh:
                fh.seek(0, os.SEEK_END)
                fh.seek(max(0, fh.tell() - ERR_TAIL))
                tail = fh.read(ERR_TAIL).decode("utf-8", "replace")      # may hold document text: debugging only (A-SEC-5)
        except OSError:
            pass
    return {"status": "error", "reason": "ocr_failed", "detail": tail or f"child exited {p.returncode}"}


def _answer(work: str, job_id: str, answer: dict) -> None:
    final = os.path.join(work, "out", f"{job_id}.json")
    with _create(final + ".final") as fh:
        json.dump(answer, fh)
    os.replace(final + ".final", final)


def serve_once(work: str, child_cmd: list = None, wait: float = 1.0, alive=None) -> bool:
    """Handles at most one pending request; returns whether one was handled. Never raises for a bad request.
    `alive` is passed to `run_child` and fires on each of its budget polls while the child runs."""
    prepare(work)
    end = time.monotonic() + wait
    while True:
        for name in sorted(os.listdir(os.path.join(work, "in"))):
            if not name.endswith(".req.json"):
                continue
            job_id = name[: -len(".req.json")]
            req = os.path.join(work, "in", name)
            binp = os.path.join(work, "in", f"{job_id}.bin")
            tmp_res = _tmp_result(work, job_id)
            if not ID_RE.fullmatch(job_id):
                _unlink(req, binp)
                continue
            try:
                with _open_regular(req) as fh:
                    body = json.load(fh)
                timeout = body["timeout"]
                if not isinstance(timeout, int) or isinstance(timeout, bool) or not 1 <= timeout <= MAX_TIMEOUT:
                    raise ValueError("bad timeout")
            except FileNotFoundError:
                _unlink(binp)                         # the supervisor gave up and cleaned: nothing to do
                continue
            except (OSError, ValueError, KeyError, TypeError, RecursionError) as e:
                _unlink(req, binp)
                _answer(work, job_id, {"status": "error", "reason": "internal", "detail": f"bad request: {type(e).__name__}"})
                return True
            out = run_child(child_cmd or DEFAULT_CHILD, req, tmp_res, timeout, alive)
            _unlink(tmp_res, tmp_res + ".err", tmp_res + ".extra", req, binp)       # request files go first: nothing left when the answer is visible
            _answer(work, job_id, out)
            return True
        if time.monotonic() >= end:
            return False
        time.sleep(0.1)
