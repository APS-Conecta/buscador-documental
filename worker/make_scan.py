# SPDX-License-Identifier: AGPL-3.0-or-later
"""Makes an image-only (scanned-looking) one-page PDF with known Spanish text, for the S1 end-to-end test."""
import sys

from tests.fixtures import scan_image

scan_image().save(sys.argv[1], "PDF", resolution=200.0)
