<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Schema 9 (the server_encrypted skip reason) for instances created at schema 1 to 8. A fresh install runs the first migration,
 * whose SQL already includes this step, so this one finds a schema_ver of 9 or more and does nothing. Works in changeSchema like the others.
 */
class Version000010Date20261027220000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		SqlScript::upgradeTo($this->db, $output, 9);
		return null;
	}
}
