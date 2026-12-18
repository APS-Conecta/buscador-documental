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
 * Schema 14 (a permanent text-lane skip purges the file's rows) for instances at schema 13. A fresh install runs the first migration,
 * whose SQL already includes this step, so this one finds a schema_ver of 14 or more and does nothing.
 */
class Version000015Date20261218180000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$current = $this->db->executeQuery('SELECT schema_ver FROM aps_search.schema_meta')->fetchOne();
		if ($current === false || (int)$current >= 14) {
			return null;
		}
		SqlScript::runAtomically($this->db, SqlScript::upgradeToV14());
		$output->info('aps_search upgraded to schema 14');
		return null;
	}
}
