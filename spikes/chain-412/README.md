<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# Worker content channel through the serving chain (412 diagnosis)

`make test-412-chain` (in `app/`) starts project `bd-412` (db, Nextcloud php-fpm, httpd 2.4 with `mod_proxy_fcgi`,
Traefik), claims a job for a file, and sends `GET /files/{id}/content` with a valid signature and a freshly fetched
etag, once through the proxy and once straight at httpd, with the etag bare (as `worker/client.py` sends it) and quoted.
It exits non-zero while any answer is not 200, prints the per-hop logs, and removes the project (set `BD_412_KEEP=1` to keep it).

## Finding

- The empty-body 412 is emitted by httpd, not by the app. The bare `If-Match` is answered 412 with an empty body
  through both entry points; the same requests reach php-fpm and are answered 200 there (the controller trims the
  quotes before it compares, `WorkerController::content`). httpd applies the RFC 9110 strong comparison to the proxied
  response: the response `ETag` is quoted (`"<etag>"`), the bare request value never equals it.
- The quoted `If-Match` is answered 200 at both entry points: the proxy adds nothing.
- The fix belongs to a follow-up: the worker sends `If-Match` quoted (`worker/client.py`, the signature covers the
  header as sent).
- Side finding: httpd drops `Authorization` before php-fpm unless `CGIPassAuth On` is set; without it the channel
  answers 401 (`auth:malformed_authorization`).
