<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Tests\integration\db;

use OCA\BuscadorDocumental\Audit\AuditLog;
use OCA\BuscadorDocumental\Audit\Pseudonyms;
use OCA\BuscadorDocumental\Db\IndexDb;
use OCA\BuscadorDocumental\Migration\SqlScript;
use OCA\BuscadorDocumental\Scope\ScopeRules;
use PDO;

/** Schema 13 (issue 123): one scope_rule per (kind, file_id), and its upgrade from schema 12 with duplicates seeded. */
class ScopeRuleUniqueSchemaTest extends DbTestCase {
	public function testTheUpgradeFoldsDuplicateRulesKeepingTheLowestId(): void {
		$this->withDuplicates(function (PDO $app): void {
			$this->assertSame(12, (int)$app->query('SELECT schema_ver FROM aps_search.schema_meta')->fetchColumn());
			foreach ([1, 2] as $_) {                                          // twice: idempotent
				foreach (SqlScript::upgradeToV13() as $st) {
					$app->exec($st);
				}
			}
			$this->assertSame(13, (int)$app->query('SELECT schema_ver FROM aps_search.schema_meta')->fetchColumn());
			$this->assertSame([
				['id' => 1, 'kind' => 'folder', 'file_id' => 11],
				['id' => 3, 'kind' => 'all_groupfolders', 'file_id' => null],
				['id' => 5, 'kind' => 'folder', 'file_id' => 12],
			], $this->rules($app)->all(), 'one rule per (kind, file_id), the lowest id of each');
			$this->assertStringContainsString('duplicate key', $this->failure(
				static fn () => $app->exec("INSERT INTO aps_search.scope_rule (kind, file_id, created_by_token) VALUES ('folder', 11, 'l')"),
			), 'the upgraded schema refuses a second rule for the same folder');
		});
	}

	public function testAfterTheUpgradeEachRuleLeavesScopeWithASingleRemove(): void {
		$this->withDuplicates(function (PDO $app): void {
			foreach (SqlScript::upgradeToV13() as $st) {
				$app->exec($st);
			}
			$rules = $this->rules($app);
			$before = $rules->current();
			$this->assertSame([11, 12], $before->folderIds);
			$this->assertTrue($before->allGroupfolders);
			$this->assertTrue($rules->remove(1, 'admin'), 'one Excluir removes the folder rule the duplicates collapsed into');
			$this->assertSame([12], $rules->current()->folderIds, 'the folder is out of scope');
			$this->assertTrue($rules->remove(3, 'admin'));
			$this->assertFalse($rules->current()->allGroupfolders, 'one Excluir clears all team folders');
		});
	}

	/** A schema-12 scratch database holding what a racing pair of `occ buscador:scope:add` runs left behind; $fn runs on it, then it is dropped. */
	private function withDuplicates(callable $fn): void {
		$name = 'bd_t_up13_' . bin2hex(random_bytes(3));
		self::admin('nextcloud')->exec("CREATE DATABASE $name OWNER nextcloud");
		try {
			self::connect('postgres', 'dev', $name)->exec('CREATE EXTENSION unaccent; CREATE EXTENSION vector');
			$app = self::connect('nextcloud', 'dev', $name);
			foreach (['000_preflight.sql', '001_schema.sql', '002_functions.sql', '003_roles.sql'] as $f) {
				foreach (SqlScript::load($f) as $st) {
					$app->exec($st);
				}
			}
			foreach ([SqlScript::upgradeToV2(), SqlScript::upgradeToV3(), SqlScript::upgradeToV4(), SqlScript::upgradeToV5(), SqlScript::upgradeToV6(), SqlScript::upgradeToV7(), SqlScript::upgradeToV8(), SqlScript::upgradeToV9(), SqlScript::upgradeToV10(), SqlScript::upgradeToV11(), SqlScript::upgradeToV12()] as $step) {
				foreach ($step as $st) {
					$app->exec($st);
				}
			}
			// ids 1/2 and 3/4 are the duplicates a racing pair left; 5 is a rule nobody raced.
			$app->exec("INSERT INTO aps_search.scope_rule (kind, file_id, created_by_token) VALUES
				('folder', 11, 'w'), ('folder', 11, 'l'), ('all_groupfolders', NULL, 'w'), ('all_groupfolders', NULL, 'l'), ('folder', 12, 'w')");
			$fn($app);
		} finally {
			self::admin('nextcloud')->exec("DROP DATABASE IF EXISTS $name WITH (FORCE)");
		}
	}

	private function rules(PDO $app): ScopeRules {
		$db = new IndexDb($this->connection($app));
		$pseudonyms = new Pseudonyms($db);
		return new ScopeRules($db, new AuditLog($db, $pseudonyms), $pseudonyms);
	}
}
