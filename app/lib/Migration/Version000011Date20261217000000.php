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
 * Text search config 2 (the folded Spanish stop-word dictionary) for instances at ts_config_ver 1. A fresh install runs
 * the first migration, whose SQL already includes this step, so this one finds a ts_config_ver of 2 and does nothing;
 * schema_ver stays 9, so the worker's schema check is untouched.
 */
class Version000011Date20261217000000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$current = $this->db->executeQuery('SELECT ts_config_ver FROM aps_search.schema_meta')->fetchOne();
		if ($current === false || (int)$current >= 2) {
			return null;
		}
		SqlScript::runAtomically($this->db, SqlScript::upgradeTsConfigV2());
		$output->info('aps_search text search config upgraded to 2');
		return null;
	}
}
