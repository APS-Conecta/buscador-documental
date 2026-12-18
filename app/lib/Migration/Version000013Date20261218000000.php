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
 * Schema 12 (the search snapshot's fallback notice code) for instances at schema 11. A fresh install runs the first
 * migration, whose SQL already includes this step, so this one finds a schema_ver of 12 or more and does nothing.
 */
class Version000013Date20261218000000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$current = $this->db->executeQuery('SELECT schema_ver FROM aps_search.schema_meta')->fetchOne();
		if ($current === false || (int)$current >= 12) {
			return null;
		}
		SqlScript::runAtomically($this->db, SqlScript::upgradeToV12());
		$output->info('aps_search upgraded to schema 12');
		return null;
	}
}
