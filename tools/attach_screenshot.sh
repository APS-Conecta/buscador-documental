#!/usr/bin/env bash
# Attaches the app's Spanish screenshot from the browser checks (app/tests/e2e/ui.sh writes it) to a release, replacing
# the file of that name the release already carries: on a v* tag, that tag's release; on a push to main, the newest
# release that is neither a draft nor a pre-release. It prints the tag and creates no tag and no release.
#
#   GH_TOKEN=... GITHUB_REPOSITORY=owner/repo GITHUB_REF_TYPE=tag|branch GITHUB_REF_NAME=... tools/attach_screenshot.sh
#
# Runs from the repository root in release.yml's shot job, where Actions sets every variable but GH_TOKEN.
set -euo pipefail

screenshot=app/dist/buscador-documental.png
if [ "$GITHUB_REF_TYPE" = tag ]; then
  tag=$GITHUB_REF_NAME
else
  tag=$(gh release list --repo "$GITHUB_REPOSITORY" --exclude-drafts --exclude-pre-releases --limit 1 --json tagName --jq '.[].tagName')
fi
if [ -z "$tag" ]; then
  echo "No published release to attach $screenshot to." >&2
  exit 1
fi
echo "Attaching $screenshot to release $tag"
gh release upload "$tag" "$screenshot" --repo "$GITHUB_REPOSITORY" --clobber
