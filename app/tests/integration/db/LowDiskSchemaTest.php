<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Tests\integration\db;

use OCA\BuscadorDocumental\Migration\SqlScript;

/** Schema 10 (issue 30): the worker's low-disk pause note, and its upgrade from schema 9. */
class LowDiskSchemaTest extends DbTestCase {
	public function testUpgradeFromSchemaNineGivesTheWorkerTheNoteAndRunsTwice(): void {
		$name = 'bd_t_up10_' . bin2hex(random_bytes(3));
		self::admin('nextcloud')->exec("CREATE DATABASE $name OWNER nextcloud");
		try {
			self::connect('postgres', 'dev', $name)->exec('CREATE EXTENSION unaccent');
			$app = self::connect('nextcloud', 'dev', $name);
			foreach (['000_preflight.sql', '001_schema.sql', '002_functions.sql', '003_roles.sql'] as $f) {
				foreach (SqlScript::load($f) as $st) {
					$app->exec($st);
				}
			}
			foreach ([SqlScript::upgradeStep(2), SqlScript::upgradeStep(3), SqlScript::upgradeStep(4), SqlScript::upgradeStep(5), SqlScript::upgradeStep(6), SqlScript::upgradeStep(7), SqlScript::upgradeStep(8), SqlScript::upgradeStep(9)] as $step) {
				foreach ($step as $st) {
					$app->exec($st);
				}
			}
			$this->assertSame(9, (int)$app->query('SELECT schema_ver FROM aps_search.schema_meta')->fetchColumn());
			$w = self::connect('bd_worker', 'dev-worker', $name);
			$this->assertStringContainsString('does not exist', $this->failure(fn () => $w->exec("SELECT aps_search.worker_note('low_disk')")), 'schema 9 has no note yet');
			foreach ([1, 2] as $_) {
				foreach (SqlScript::upgradeStep(10) as $st) {
					$app->exec($st);
				}
			}
			$this->assertSame(10, (int)$app->query('SELECT schema_ver FROM aps_search.schema_meta')->fetchColumn());

			$w->exec("SELECT aps_search.worker_note('low_disk')");
			$this->assertSame('low_disk', $app->query("SELECT value FROM aps_search.settings WHERE key = 'worker_pause'")->fetchColumn());
			$w->exec('SELECT aps_search.worker_note(NULL)');
			$this->assertSame(false, $app->query("SELECT value FROM aps_search.settings WHERE key = 'worker_pause'")->fetchColumn());
		} finally {
			self::admin('nextcloud')->exec("DROP DATABASE IF EXISTS $name WITH (FORCE)");
		}
	}
}
