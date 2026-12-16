#!/usr/bin/env bash
# A-OPS-5: install the release tarball into a stock Nextcloud (no bind mount, own `bd-install` project), enable it, check the
# doctor, index one document with the worker and find it. NC_IMAGE overrides the Nextcloud image (the non-blocking NC 35 job).
set -euo pipefail
cd "$(dirname "$0")/../../.."
C="docker compose -f compose.install.yaml"
OCC="$C exec -T --user www-data nextcloud php occ"
PSQL="$C exec -T db psql -U postgres -d nextcloud -tAq"
SECRET=bd-install-toy-secret-0123456789abcdef
PASS=0
ok() { PASS=$((PASS + 1)); echo "  ok - $*"; }
die() { echo "  FAIL - $*" >&2; exit 1; }
cleanup() { $C --profile worker down -v --remove-orphans >/dev/null 2>&1 || true; rm -rf "${TMP:-/nonexistent}"; }
trap cleanup EXIT
TMP=$(mktemp -d /tmp/bd-install.XXXXXX)
TARBALL=$(ls app/dist/buscador_documental-*.tar.gz | head -1)
[ -f "$TARBALL.sha256" ] || die "no checksum next to the tarball"
(cd app/dist && sha256sum -c "$(basename "$TARBALL").sha256" >/dev/null) || die "checksum does not match"
ok "tarball present and its checksum verifies"

$C --profile worker down -v --remove-orphans >/dev/null 2>&1 || true
$C up -d --wait
$C --profile worker build worker >/dev/null
$C --profile worker up -d --wait parser >/dev/null
$C cp "$TARBALL" nextcloud:/tmp/app.tar.gz
$C exec -T nextcloud sh -c 'tar xzf /tmp/app.tar.gz -C /var/www/html/custom_apps && chown -R www-data:www-data /var/www/html/custom_apps/buscador_documental'
$OCC app:enable buscador_documental ${NC_FORCE:+--force} >/dev/null || die "the app did not enable"
ok "the app enabled on a clean install ($($OCC app:list | grep -c buscador_documental) listing)"
[ "$($PSQL -c 'select schema_ver from aps_search.schema_meta')" = 10 ] || die "schema was not created at version 10"
ok "the index schema was created (version 10)"
$OCC config:system:set trusted_domains 2 --value=nextcloud >/dev/null
# The suite adopts its generated worker secret from the environment (issue 43); a repeated run is a no-op.
$C exec -T --user www-data -e BD_WORKER_SECRET="$SECRET" nextcloud php occ buscador:adopt-secret >/dev/null || die "the worker secret was not adopted from the environment"
$C exec -T --user www-data -e BD_WORKER_SECRET="$SECRET" nextcloud php occ buscador:adopt-secret >/dev/null || die "a repeated adoption failed"
ok "the worker secret was adopted from BD_WORKER_SECRET (and adopting it again changes nothing)"
[ "$($PSQL -c "select count(*) from oc_systemtag where name = 'rag-excluded'")" = 1 ] || die "enabling the app did not create the rag-excluded tag (indexing would fail closed)"
ok "the exclusion tag exists after enabling"
$OCC buscador:doctor --json > "$TMP/doctor.json" || true
python3 - "$TMP/doctor.json" <<'PY' || die "doctor reports a failure on a fresh install"
import json, sys
checks = json.load(open(sys.argv[1]))
bad = [c for c in checks if c["status"] == "fail"]
print("   doctor:", {c["id"]: c["status"] for c in checks})
sys.exit(1 if bad else 0)
PY
ok "doctor has no failure on a fresh install"

R=$(head -c 3 /dev/urandom | od -An -tx1 | tr -d ' \n')
$C exec -T --user www-data -e OC_PASS=install-pass-123 nextcloud php occ user:add --password-from-env inst_a >/dev/null
printf 'Informe de instalacion %s con hemoglobina glicosilada\n' "$R" > "$TMP/informe.txt"
$C exec -T --user www-data nextcloud mkdir -p /var/www/html/data/inst_a/files/Docs
$C cp "$TMP/informe.txt" nextcloud:/var/www/html/data/inst_a/files/Docs/informe.txt
$C exec -T nextcloud chown www-data:www-data /var/www/html/data/inst_a/files/Docs/informe.txt
$OCC files:scan inst_a >/dev/null
fid() { $PSQL -c "select f.fileid from oc_filecache f join oc_storages s on s.numeric_id=f.storage where s.id='home::inst_a' and f.path='files/$1'"; }
DOCS=$(fid Docs)
$OCC buscador:scope:add --folder-id="$DOCS" >/dev/null
FID=$(fid Docs/informe.txt)
$PSQL -c "insert into aps_search.outbox (file_id, kind) values ($FID, 'file') on conflict do nothing"
JOB=$($OCC background-job:list --class='OCA\BuscadorDocumental\Job\ProcessOutbox' --output=json | python3 -c 'import json,sys; print(json.load(sys.stdin)[0]["id"])')
$OCC background-job:execute "$JOB" --force-execute >/dev/null
run_worker() { $C --profile worker run --rm --no-deps -T -e BD_WORKER_SECRET="$SECRET" worker python3 "$@"; }
# The web server checks a worker's signature against the app config it cached up to 3 s earlier (OC\AppConfig::LOCAL_CACHE_TTL),
# so it can still refuse a secret adopted that recently, and a refused pass leaves its job leased for 900 s (issue 144). The
# probe signs a request for job 0, which holds no claim: 403 comes only after the signature verified, 401 before.
PROBE='import client, os, requests, sys
api = client.WorkerClient(os.environ["BD_BASE_URL"], os.environ["BD_WORKER_ID"], os.environ["BD_WORKER_SECRET"])
path = client.PREFIX + "/files/0/meta"
try:
    answer = api.session.get(api.base + path, headers=api.headers("GET", path, 0, 0), allow_redirects=False, timeout=10).status_code
except requests.RequestException as e:
    answer = type(e).__name__
print(answer)
sys.exit(answer != 403)'
PROBE_SECONDS=30
DEADLINE=$((SECONDS + PROBE_SECONDS))
# ANSWER holds the probe's last answer: the status code or a request error's class name, never the body, and none
# when the probe container printed nothing.
until ANSWER=$(run_worker -c "$PROBE" 2>/dev/null); do
	[ "$SECONDS" -lt "$DEADLINE" ] || die "the worker channel did not accept the adopted secret within $PROBE_SECONDS s (last answer ${ANSWER:-none})"
done
ok "the worker channel accepts the adopted secret"
PASSES=()
for _ in 1 2 3; do rc=0; run_worker main.py --once >/dev/null 2>&1 || rc=$?; PASSES+=("$rc"); done
STATE=$($PSQL -c "select coalesce((select text_state from aps_search.file_state where file_id = $FID), 'none')")
[ "$STATE" = indexed ] || die "the document was not indexed by the installed app (worker passes exited ${PASSES[*]}; text_state $STATE)"
ok "a document was read by the worker from the installed app"
APP=/var/www/html/custom_apps/buscador_documental
HITS=$($C exec -T --user www-data nextcloud php -r '
require "/var/www/html/lib/base.php";
$s = \OC::$server->get(\OCA\BuscadorDocumental\Search\Searcher::class);
$r = $s->search("inst_a", \OCA\BuscadorDocumental\Search\SearchRequest::fromArray(["query" => "hemoglobina", "mode" => "exacta"]));
echo count($r["hits"]);
' 2>/dev/null | tail -1)
[ "$HITS" = 1 ] || die "the search did not find the document (hits: '$HITS')"
ok "the installed app found the document"
CODE=$(curl -s -o /dev/null -w '%{http_code}' -u admin:admin http://127.0.0.1:8192/index.php/apps/buscador_documental/)
[ "$CODE" = 200 ] || die "the app page answered $CODE"
for f in js/buscador_documental-main.mjs css/buscador_documental-style.css; do
	[ "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8192/custom_apps/buscador_documental/$f)" = 200 ] || die "$f is not served"
done
ok "the app page and its bundle are served"
echo "install OK ($PASS checks)"
