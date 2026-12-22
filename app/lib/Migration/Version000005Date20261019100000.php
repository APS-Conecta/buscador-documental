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
 * Schema 5 (S6) for instances created at schema 1 to 4. A fresh install runs the first migration, whose SQL already includes
 * the S4 step, so this one finds a schema_ver of 5 or more and does nothing. Works in changeSchema like the others.
 */
class Version000005Date20261019100000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		SqlScript::upgradeTo($this->db, $output, 5);
		return null;
	}
}
