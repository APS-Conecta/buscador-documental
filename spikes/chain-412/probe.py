# SPDX-FileCopyrightText: 2026 APS Conecta
# SPDX-License-Identifier: AGPL-3.0-or-later
"""GET /files/{id}/content with a signed, freshly fetched etag, through the proxy and straight at httpd."""
import os
import sys

import requests

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "worker"))
import client  # noqa: E402

HOPS = {"proxy": "http://127.0.0.1:8193/index.php", "httpd": "http://127.0.0.1:8194/index.php"}
fid, job, epoch = sys.argv[1], int(sys.argv[2]), int(sys.argv[3])
bad = 0
for hop, base in HOPS.items():
    api = client.WorkerClient(base, "worker-1", os.environ["BD_SECRET"], timeout=30)
    etag = api.meta(int(fid), job, epoch)["etag"]
    for label, if_match in (("bare", etag), ("quoted", f'"{etag}"')):
        path = f"{client.PREFIX}/files/{fid}/content"
        r = requests.get(base + path, headers=api.headers("GET", path, job, epoch, if_match=if_match), allow_redirects=False, timeout=30)
        print(f"{hop} If-Match {label}: status={r.status_code} body={r.content[:40]!r} server={r.headers.get('Server')}")
        bad += r.status_code != 200
sys.exit(1 if bad else 0)
