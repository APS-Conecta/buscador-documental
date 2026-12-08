# SPDX-License-Identifier: AGPL-3.0-or-later
import json
import os
import pathlib
import subprocess
import sys

SCRIPT = pathlib.Path(__file__).parent.parent / "attach_screenshot.sh"
SCREENSHOT = "app/dist/buscador-documental.png"
REPO = "APS-Conecta/buscador-documental"
UPLOAD = ["release", "upload"]

# A stand-in for the gh CLI: it logs each call as a JSON line and answers `release list` from FAKE_GH_RELEASES
# (newest first) with gh's own filters. Any other command fails, so a call the script must not make cannot pass.
FAKE_GH = """#!{python}
import json, os, sys
args = sys.argv[1:]
with open(os.environ["FAKE_GH_LOG"], "a") as log:
    log.write(json.dumps(args) + "\\n")
def value(flag):
    return args[args.index(flag) + 1] if flag in args else None
if args[:2] == ["release", "list"]:
    if value("--json") != "tagName" or value("--jq") != ".[].tagName":
        sys.exit("fake gh: unsupported output form")
    releases = json.loads(os.environ["FAKE_GH_RELEASES"])
    if "--exclude-drafts" in args:
        releases = [r for r in releases if not r["isDraft"]]
    if "--exclude-pre-releases" in args:
        releases = [r for r in releases if not r["isPrerelease"]]
    for r in releases[: int(value("--limit") or 30)]:
        print(r["tagName"])
elif args[:2] != ["release", "upload"]:
    sys.exit("fake gh: unsupported command")
"""


def release(tag, draft=False, pre=False):
    return {"tagName": tag, "isDraft": draft, "isPrerelease": pre}


# Newest first, as gh lists them: a pre-release and a draft sit above the newest published release.
RELEASES = [release("v0.3.0-rc.1", pre=True), release("v0.2.1", draft=True), release("v0.2.0"), release("v0.1.0")]


def upload(tag):
    return [*UPLOAD, tag, SCREENSHOT, "--repo", REPO, "--clobber"]


def attach(tmp_path, releases, ref_type, ref_name):
    """Runs the script as release.yml's shot job does, with the fake gh first on PATH; returns the run and gh's calls."""
    bin_dir = tmp_path / "bin"
    bin_dir.mkdir()
    gh = bin_dir / "gh"
    gh.write_text(FAKE_GH.format(python=sys.executable))
    gh.chmod(0o755)
    log = tmp_path / "gh.log"
    log.touch()
    env = {
        "PATH": f"{bin_dir}:{os.environ['PATH']}",
        "FAKE_GH_LOG": str(log),
        "FAKE_GH_RELEASES": json.dumps(releases),
        "GITHUB_REPOSITORY": REPO,
        "GITHUB_REF_TYPE": ref_type,
        "GITHUB_REF_NAME": ref_name,
    }
    run = subprocess.run(["bash", str(SCRIPT)], env=env, capture_output=True, text=True)
    return run, [json.loads(line) for line in log.read_text().splitlines()]


def test_a_push_to_main_replaces_the_screenshot_on_the_newest_published_release(tmp_path):
    run, calls = attach(tmp_path, RELEASES, "branch", "main")
    assert run.returncode == 0, run.stderr
    assert [c[:2] for c in calls] == [["release", "list"], UPLOAD]  # creates no tag and no release
    assert calls[1] == upload("v0.2.0")
    assert "release v0.2.0" in run.stdout


def test_a_v_tag_replaces_the_screenshot_on_its_own_release(tmp_path):
    run, calls = attach(tmp_path, RELEASES, "tag", "v0.3.0-rc.1")
    assert run.returncode == 0, run.stderr
    assert calls == [upload("v0.3.0-rc.1")]
    assert "release v0.3.0-rc.1" in run.stdout


def test_a_push_to_main_with_no_published_release_uploads_nothing(tmp_path):
    run, calls = attach(tmp_path, [release("v0.2.1", draft=True), release("v0.3.0-rc.1", pre=True)], "branch", "main")
    assert run.returncode == 1
    assert [c for c in calls if c[:2] == UPLOAD] == []
    assert run.stderr == f"No published release to attach {SCREENSHOT} to.\n"
