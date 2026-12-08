#!/usr/bin/env bash
# Attaches the app's Spanish screenshot from the browser checks (app/tests/e2e/ui.sh writes it) to the release of a
# v* tag, replacing the file of that name the release already carries. Runs from the repository root in release.yml's
# shot job, with GH_TOKEN set.
set -euo pipefail

gh release upload "$GITHUB_REF_NAME" app/dist/buscador-documental.png --repo "$GITHUB_REPOSITORY" --clobber
