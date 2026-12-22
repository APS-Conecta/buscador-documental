<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Controller;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;

/** A JSON answer no cache may keep: the controllers' answers depend on who asks. */
trait NoStoreJson {
	/** @param array<string, mixed> $data */
	private function json(array $data, int $status = Http::STATUS_OK): JSONResponse {
		$r = new JSONResponse($data, $status);
		$r->addHeader('Cache-Control', 'no-store');
		return $r;
	}
}
