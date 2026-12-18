<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Tests\integration\db;

use OCA\BuscadorDocumental\Migration\SqlScript;
use PDO;

/** Schema 14 (issue 85): a permanent text-lane skip purges the file's rows, and its upgrade from schema 13. */
class SkipPurgeSchemaTest extends DbTestCase {
	public function testTheUpgradePurgesWhatSkippedFilesStillHoldAndRunsTwice(): void {
		$this->withLeftovers(function (PDO $app): void {
			$this->assertSame(13, (int)$app->query('SELECT schema_ver FROM aps_search.schema_meta')->fetchColumn());
			foreach ([1, 2] as $_) {                                          // twice: idempotent
				foreach (SqlScript::upgradeToV14() as $st) {
					$app->exec($st);
				}
			}
			$this->assertSame(14, (int)$app->query('SELECT schema_ver FROM aps_search.schema_meta')->fetchColumn());
			foreach (['page', 'chunk'] as $t) {
				$this->assertSame(0, (int)$app->query("SELECT count(*) FROM aps_search.$t WHERE file_id = 10")->fetchColumn(), "the skipped file's $t rows are gone");
				$this->assertSame(1, (int)$app->query("SELECT count(*) FROM aps_search.$t WHERE file_id = 11")->fetchColumn(), "the indexed file keeps its $t rows");
			}
			$this->assertSame(0, (int)$app->query('SELECT count(*) FROM aps_search.chunk_vec_1 WHERE file_id = 10')->fetchColumn(), 'the skipped file\'s vectors are gone');
			$this->assertSame(1, (int)$app->query('SELECT count(*) FROM aps_search.chunk_vec_1 WHERE file_id = 11')->fetchColumn(), 'the indexed file keeps its vectors');
		});
	}

	public function testAnUpgradedInstanceRunsWhatAFreshInstallRuns(): void {
		$this->withLeftovers(function (PDO $app): void {
			foreach (SqlScript::upgradeToV14() as $st) {
				$app->exec($st);
			}
			$this->assertSame(
				$this->functionDef($this->app(), 'aps_search.fail_job(bigint,bigint,text,boolean)'),
				$this->functionDef($app, 'aps_search.fail_job(bigint,bigint,text,boolean)'),
				'an upgraded instance runs what a fresh install runs',
			);
		});
	}

	/** A schema-13 scratch database holding what the old text branch left behind: a skipped file with its pages, chunks and vectors, beside an indexed file that keeps them; $fn runs on it, then it is dropped. */
	private function withLeftovers(callable $fn): void {
		$name = 'bd_t_up14_' . bin2hex(random_bytes(3));
		self::admin('nextcloud')->exec("CREATE DATABASE $name OWNER nextcloud");
		try {
			self::connect('postgres', 'dev', $name)->exec('CREATE EXTENSION unaccent; CREATE EXTENSION vector');
			$app = self::connect('nextcloud', 'dev', $name);
			foreach (['000_preflight.sql', '001_schema.sql', '002_functions.sql', '003_roles.sql'] as $f) {
				foreach (SqlScript::load($f) as $st) {
					$app->exec($st);
				}
			}
			foreach ([SqlScript::upgradeToV2(), SqlScript::upgradeToV3(), SqlScript::upgradeToV4(), SqlScript::upgradeToV5(), SqlScript::upgradeToV6(), SqlScript::upgradeToV7(), SqlScript::upgradeToV8(), SqlScript::upgradeToV9(), SqlScript::upgradeToV10(), SqlScript::upgradeToV11(), SqlScript::upgradeToV12(), SqlScript::upgradeToV13()] as $step) {
				foreach ($step as $st) {
					$app->exec($st);
				}
			}
			$app->exec("SELECT aps_search.create_generation(1, 'bge-m3', 'bge-m3:567m', 'sha256:abc', 3, 'f16', '', '', 8192)");
			$app->exec("INSERT INTO aps_search.file_state (file_id, etag, text_state, skip_reason) VALUES (10, 'e1', 'skipped', 'server_encrypted'), (11, 'e1', 'indexed', NULL)");
			$app->exec("INSERT INTO aps_search.page (file_id, page_no, text, source) VALUES (10, 1, 'texto privado', 'layer'), (11, 1, 'texto publico', 'layer')");
			foreach ([10, 11] as $id) {
				$c = $app->prepare('INSERT INTO aps_search.chunk (file_id, page_no, ord, text) VALUES (?, 1, 0, ?) RETURNING chunk_id');
				$c->execute([$id, "texto $id"]);
				$app->prepare('INSERT INTO aps_search.chunk_vec_1 (chunk_id, file_id, vec) VALUES (?, ?, ?::halfvec)')->execute([(int)$c->fetchColumn(), $id, '[1,0,0]']);
			}
			$fn($app);
		} finally {
			self::admin('nextcloud')->exec("DROP DATABASE IF EXISTS $name WITH (FORCE)");
		}
	}
}
