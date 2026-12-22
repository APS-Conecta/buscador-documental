#!/usr/bin/env bash
# Encrypted backup of the Buscador Documental search schema (aps_search), page text included (S5, ADR-0015, A-OPS-2).
#
#   BD_BACKUP_KEY_FILE=/safe/place/backup.key  PGHOST=... PGUSER=... PGDATABASE=... PGPASSWORD=...  tools/backup.sh OUT.bak
#
# Writes OUT.bak (pg_dump custom format, AES-256-CBC with PBKDF2), OUT.bak.sha256 (detects corruption), OUT.bak.hmac (a keyed
# checksum: without the key file nobody can change the backup and have restore accept it) and OUT.bak.meta
# (counts and the schema version, no names or text). Needs pg_dump, psql and openssl. The passphrase is derived from the WHOLE key
# file, which must be at least 32 bytes and readable by you only; keep it apart from the backup (anyone with both reads every
# indexed word). CBC itself does not authenticate, so restore checks the keyed checksum (.hmac) before it decrypts anything; keep the key apart from the backup.
set -euo pipefail
# HMAC-SHA256 (RFC 2104) of stdin as lowercase hex, built from plain digests so the key stays off every command line.
# $1 is the 64-character hex MAC key: exactly one SHA-256 block, used as is (no pre-hashing).
hmac_sha256() {
	local i c ipad='' opad=''
	for (( i = 0; i < 64; i++ )); do
		printf -v c '%d' "'${1:i:1}"
		printf -v ipad '%s\\x%02x' "$ipad" $(( c ^ 0x36 ))
		printf -v opad '%s\\x%02x' "$opad" $(( c ^ 0x5c ))
	done
	{ printf '%b' "$opad"; { printf '%b' "$ipad"; cat; } | openssl dgst -sha256 -binary; } | openssl dgst -sha256 -r | cut -d' ' -f1
}
OUT=${1:?usage: backup.sh OUT.bak}
KEY=${BD_BACKUP_KEY_FILE:?set BD_BACKUP_KEY_FILE to a file holding the encryption key}
[ -f "$KEY" ] && [ ! -L "$KEY" ] || { echo "backup: the key file does not exist (or is a symbolic link)" >&2; exit 2; }
[ "$(wc -c < "$KEY")" -ge 32 ] || { echo "backup: the key file must hold at least 32 bytes" >&2; exit 2; }
mode=$(stat -c %a "$KEY")
if [ "$mode" != "600" ] && [ "$mode" != "400" ]; then
	echo "backup: the key file must be readable by its owner only (chmod 600)" >&2; exit 2
fi
if [ -e "$OUT" ] || [ -L "$OUT" ]; then echo "backup: $OUT already exists" >&2; exit 2; fi
have=$(psql -qAt -c "select 1 from pg_namespace where nspname = 'aps_search'") || { echo "backup: cannot query the database (check the connection settings)" >&2; exit 2; }
[ "$have" = 1 ] || { echo "backup: there is no aps_search schema in this database" >&2; exit 2; }

BD_BACKUP_PASS=$(openssl dgst -sha256 -r < "$KEY" | cut -d' ' -f1)
export BD_BACKUP_PASS
BD_BACKUP_MAC=$( { printf 'mac:'; cat "$KEY"; } | openssl dgst -sha256 -r | cut -d' ' -f1)   # a second secret derived from the key file, never the passphrase itself
export BD_BACKUP_MAC
START=$(date +%s)
umask 077
# Every file is written under a .part name and renamed together at the end, so a failed run leaves nothing behind.
SUFFIXES=("" .sha256 .hmac .meta)
trap 'for s in "${SUFFIXES[@]}"; do rm -f "$OUT$s.part"; done' ERR EXIT
pg_dump -Fc --schema=aps_search | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -pass env:BD_BACKUP_PASS > "$OUT.part"
sha256sum "$OUT.part" | cut -d' ' -f1 > "$OUT.sha256.part"
hmac_sha256 "$BD_BACKUP_MAC" < "$OUT.part" > "$OUT.hmac.part"
psql -qAt -F' ' -c "select 'schema_ver', schema_ver from aps_search.schema_meta
	union all select 'pages', count(*) from aps_search.page
	union all select 'chunks', count(*) from aps_search.chunk
	union all select 'files_indexed', count(*) from aps_search.file_state where text_state = 'indexed'
	union all select 'generations', count(*) from aps_search.embedding_profile
	order by 1" > "$OUT.meta.part"
for s in .sha256 .hmac .meta ""; do mv "$OUT$s.part" "$OUT$s"; done
echo "backup: $OUT ($(wc -c < "$OUT") bytes) in $(( $(date +%s) - START )) s"
