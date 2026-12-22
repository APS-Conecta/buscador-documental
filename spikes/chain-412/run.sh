#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
# Reproduces the worker content channel (If-Match on GET /files/{id}/content) through the production serving chain
# (proxy -> httpd -> php-fpm) with a valid signature and a freshly fetched etag; probe.py prints the status of each hop.
set -euo pipefail
cd "$(dirname "$0")"
C="docker compose -f compose.yaml"
OCC="$C exec -T --user www-data nextcloud php occ"
PSQL="$C exec -T db psql -U postgres -d nextcloud -tAq"
SECRET=bd-412-toy-secret-0123456789abcdef0123
trap '$C logs --no-color web nextcloud proxy > "${BD_412_LOGS:-/tmp/bd-412.log}" 2>&1; [ -n "${BD_412_KEEP:-}" ] || $C down -v --remove-orphans >/dev/null 2>&1' EXIT

$C up -d --quiet-pull --wait db
$C up -d --quiet-pull nextcloud
# Give up after INSTALL_DEADLINE seconds so a Nextcloud that never installs fails the target instead of hanging it.
INSTALL_DEADLINE=${BD_412_INSTALL_DEADLINE:-600}
SECONDS=0
until $OCC status 2>/dev/null | grep -q 'installed: true'; do
  if [ "$SECONDS" -ge "$INSTALL_DEADLINE" ]; then echo "chain-412: Nextcloud did not report 'installed: true' within ${INSTALL_DEADLINE}s" >&2; exit 1; fi
  sleep 5
done
$C up -d --quiet-pull web proxy
$OCC app:enable buscador_documental >/dev/null
$OCC config:system:set trusted_domains 1 --value=web >/dev/null
$OCC config:app:set buscador_documental worker_secret --value="$SECRET" --sensitive >/dev/null
$C exec -T --user www-data -e OC_PASS=alice-pass-123 nextcloud php occ user:add --password-from-env --display-name=Alice alice >/dev/null 2>&1
$C exec -T --user www-data nextcloud sh -c 'mkdir -p data/alice/files && echo chain-412 > data/alice/files/a.txt'
$OCC files:scan alice >/dev/null
FID=$($PSQL -c "select f.fileid from oc_filecache f join oc_storages s on s.numeric_id=f.storage where s.id='home::alice' and f.path='files/a.txt'")
$C exec -T --user www-data nextcloud php custom_apps/buscador_documental/tests/canary/enqueue.php ensure-tag >/dev/null
$C exec -T --user www-data nextcloud php custom_apps/buscador_documental/tests/canary/enqueue.php enqueue "$FID" >/dev/null
CLAIM=$($PSQL -F, -c "select job_id, lease_epoch from aps_search.claim_job('text', 1, 'worker-1', 600)")
rc=0
BD_SECRET=$SECRET python3 probe.py "$FID" "${CLAIM%,*}" "${CLAIM#*,}" || rc=$?
# Forensics per hop: the status httpd answered against the status php-fpm answered for the same If-Match.
$C logs --no-color web nextcloud | grep -E '^(web|nextcloud)-1 +\| (httpd|fpm) .*(content|if-match=\[[0-9a-f"\\]+\])' || true
exit $rc
