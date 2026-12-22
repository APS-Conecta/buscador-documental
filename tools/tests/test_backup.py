# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
"""tools/backup.sh with stub pg_dump and psql: a failed run leaves no file of its own."""
import os
import pathlib
import subprocess

import pytest

SCRIPT = pathlib.Path(__file__).parents[1] / "backup.sh"
SIDES = ("", ".sha256", ".hmac", ".meta")


@pytest.fixture
def env(tmp_path):
    bin_dir = tmp_path / "bin"
    bin_dir.mkdir()
    (bin_dir / "pg_dump").write_text("#!/bin/sh\necho dump\n")
    # Answers the schema check; the counts query (it reads schema_meta) fails unless PSQL_OK is set.
    (bin_dir / "psql").write_text(
        '#!/bin/sh\ncase "$*" in *schema_meta*) [ -n "$PSQL_OK" ] && echo "schema_ver 1" || '
        '{ echo "connection to server lost" >&2; exit 2; };; *) echo 1;; esac\n'
    )
    for f in bin_dir.iterdir():
        f.chmod(0o755)
    key = tmp_path / "key"
    key.write_text("k" * 40)
    key.chmod(0o600)
    return {**os.environ, "PATH": f"{bin_dir}:{os.environ['PATH']}", "BD_BACKUP_KEY_FILE": str(key)}


def run(env, out, **extra):
    return subprocess.run(["bash", str(SCRIPT), str(out)], env={**env, **extra}, capture_output=True, text=True)


def leftovers(out):
    return [s for s in SIDES + (".part",) if pathlib.Path(f"{out}{s}").exists()]


def test_a_failed_run_leaves_nothing_and_the_same_name_works_again(env, tmp_path):
    out = tmp_path / "x.bak"
    assert run(env, out).returncode != 0
    assert leftovers(out) == []
    assert run(env, out, PSQL_OK="1").returncode == 0
    assert [s for s in SIDES if pathlib.Path(f"{out}{s}").exists()] == list(SIDES)


@pytest.mark.parametrize("side", [".meta", ".sha256"])
def test_a_file_that_existed_before_a_failed_run_is_left_unchanged(env, tmp_path, side):
    out = tmp_path / "x.bak"
    pathlib.Path(f"{out}{side}").write_text("mine")
    assert run(env, out).returncode != 0
    assert pathlib.Path(f"{out}{side}").read_text() == "mine"
    assert leftovers(out) == [side]
