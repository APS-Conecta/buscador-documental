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
 * Schema 8 (the snapshot capped flag) for instances created at schema 1 to 7. A fresh install runs the first migration, whose SQL
 * already includes this step, so this one finds schema_ver 8 and does nothing. Works in changeSchema like the others.
 */
class Version000009Date20261027200000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		SqlScript::upgradeTo($this->db, $output, 8);
		return null;
	}
}
