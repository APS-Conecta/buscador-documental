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
 * Schema 13 (one scope_rule per kind and file_id) for instances at schema 12. A fresh install runs the first migration,
 * whose SQL already includes this step, so this one finds a schema_ver of 13 or more and does nothing.
 */
class Version000014Date20261218120000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$current = $this->db->executeQuery('SELECT schema_ver FROM aps_search.schema_meta')->fetchOne();
		if ($current === false || (int)$current >= 13) {
			return null;
		}
		SqlScript::runAtomically($this->db, SqlScript::upgradeToV13());
		$output->info('aps_search upgraded to schema 13');
		return null;
	}
}
