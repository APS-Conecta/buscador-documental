<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Tests\integration\db;

use OCA\BuscadorDocumental\Migration\SqlScript;
use OCA\BuscadorDocumental\Migration\Teardown;
use PDO;
use RuntimeException;

class MigrationTest extends DbTestCase {
	public function testAccentedSpanishStopWordsAreDroppedFolded(): void {
		$app = $this->app();
		$tsv = (string)$app->query("SELECT to_tsvector('aps_search.spanish_unaccent', 'informe más reciente que está disponible')")->fetchColumn();
		$this->assertStringNotContainsString("'mas'", $tsv, 'the folded stop word mas is not indexed');
		$this->assertStringNotContainsString("'esta'", $tsv, 'the folded stop word esta is not indexed');
		$withoutTilde = (string)$app->query("SELECT to_tsvector('aps_search.spanish_unaccent', 'protocolo mas actualizado')")->fetchColumn();
		$this->assertStringNotContainsString("'mas'", $withoutTilde, 'text without the tilde drops the same stop word');
		foreach (['más', 'también', 'había', 'tenía', 'será', 'sí'] as $w) {
			$st = $app->prepare('SELECT to_tsvector(\'aps_search.spanish_unaccent\', ?)');
			$st->execute([$w]);
			$this->assertSame('', (string)$st->fetchColumn(), "$w is dropped as a stop word");
		}
		$q = (string)$app->query("SELECT websearch_to_tsquery('aps_search.spanish_unaccent', 'protocolo más actualizado')")->fetchColumn();
		$this->assertSame("'protocol' & 'actualiz'", $q, 'an accented stop word is not a mandatory query term');
	}

	public function testTheFoldedStopStepUpgradesAnIndexedDatabaseInPlace(): void {
		$name = 'bd_t_ts2_' . bin2hex(random_bytes(3));
		self::admin('nextcloud')->exec("CREATE DATABASE $name OWNER nextcloud");
		try {
			self::connect('postgres', 'dev', $name)->exec('CREATE EXTENSION unaccent; CREATE EXTENSION vector');
			$app = self::connect('nextcloud', 'dev', $name);
			foreach (SqlScript::up() as $st) {
				$app->exec($st);
			}
			// Back to the pre-step text search config, as bd_owner: hword/word carry unaccent + spanish_stem, the ascii
			// token types the plain stemmer the COPY left them, and no folded dictionary exists.
			$app->exec('SET ROLE bd_owner');
			$app->exec("ALTER TEXT SEARCH CONFIGURATION aps_search.spanish_unaccent ALTER MAPPING FOR hword, hword_part, word WITH public.unaccent, pg_catalog.spanish_stem");
			$app->exec("ALTER TEXT SEARCH CONFIGURATION aps_search.spanish_unaccent ALTER MAPPING FOR asciiword, asciihword, hword_asciipart WITH pg_catalog.spanish_stem");
			$app->exec('DROP TEXT SEARCH DICTIONARY IF EXISTS aps_search.spanish_folded_stop');
			$app->exec('RESET ROLE');
			$app->exec("UPDATE aps_search.schema_meta SET schema_ver = 10, ts_config_ver = 1");
			// A chunk indexed before the step: its stored tsv keeps the shape it was written with.
			$app->exec("INSERT INTO aps_search.file_state (file_id, etag, text_state) VALUES (1, 'e1', 'indexed')");
			$app->exec("INSERT INTO aps_search.chunk (file_id, page_no, ord, heading, text) VALUES (1, 1, 0, 'Informe', 'informe mas reciente')");
			$oldTsv = (string)$app->query('SELECT tsv::text FROM aps_search.chunk WHERE file_id = 1')->fetchColumn();
			$this->assertStringContainsString("'mas'", $oldTsv, 'the pre-step index really holds the stop word');
			foreach ([1, 2] as $_) {                                          // twice: idempotent
				foreach (SqlScript::upgradeStep(11) as $st) {
					$app->exec($st);
				}
			}
			$this->assertSame(11, (int)$app->query('SELECT schema_ver FROM aps_search.schema_meta')->fetchColumn());
			$this->assertSame(2, (int)$app->query('SELECT ts_config_ver FROM aps_search.schema_meta')->fetchColumn());
			$this->assertSame($oldTsv, (string)$app->query('SELECT tsv::text FROM aps_search.chunk WHERE file_id = 1')->fetchColumn(), 'an upgrade never rewrites stored vectors');
			$app->exec("INSERT INTO aps_search.chunk (file_id, page_no, ord, heading, text) VALUES (2, 1, 0, 'Protocolo', 'protocolo mas actualizado')");
			$this->assertStringNotContainsString("'mas'", (string)$app->query('SELECT tsv::text FROM aps_search.chunk WHERE file_id = 2')->fetchColumn(), 'rows written after the upgrade drop the stop word');
			$this->assertSame($this->mapping($this->app()), $this->mapping($app), 'an upgraded instance runs what a fresh install runs');
		} finally {
			self::admin('nextcloud')->exec("DROP DATABASE IF EXISTS $name WITH (FORCE)");
		}
	}

	/** @return array<string, string> the dictionaries mapped for each word-like token type of the config */
	private function mapping(PDO $db): array {
		$rows = $db->query("SELECT tt.alias, m.mapdict::regdictionary::text AS dict FROM pg_ts_config_map m
			JOIN pg_ts_config c ON c.oid = m.mapcfg
			JOIN ts_token_type('default') tt ON tt.tokid = m.maptokentype
			WHERE c.cfgname = 'spanish_unaccent' AND c.cfgnamespace = 'aps_search'::regnamespace
			ORDER BY tt.alias")->fetchAll(PDO::FETCH_KEY_PAIR);
		return array_map(static fn (string $d): string => trim($d), $rows);
	}

	public function testPreflightNamesTheAdminStepWhenUnaccentIsMissing(): void {
		$name = 'bd_t_pre_' . bin2hex(random_bytes(3));
		self::admin('nextcloud')->exec("CREATE DATABASE $name OWNER nextcloud");
		try {
			$app = self::connect('nextcloud', 'dev', $name);
			$msg = $this->failure(static fn () => $app->exec(SqlScript::up()[0]));
			$this->assertStringContainsString('unaccent', $msg);
			$this->assertStringContainsString('administrator', $msg);
			$left = $app->query("SELECT count(*) FROM pg_namespace WHERE nspname = 'aps_search'")->fetchColumn();
			$this->assertSame(0, (int)$left, 'nothing may be created before the preflight passes');
		} finally {
			self::admin('nextcloud')->exec("DROP DATABASE IF EXISTS $name WITH (FORCE)");
		}
	}

	public function testSchemaAndTextSearchConfigExist(): void {
		$app = $this->app();
		$this->assertSame(14, (int)$app->query("SELECT schema_ver FROM aps_search.schema_meta")->fetchColumn());
		$this->assertSame(1, (int)$app->query("SELECT count(*) FROM pg_ts_config c JOIN pg_namespace n ON n.oid = c.cfgnamespace WHERE n.nspname = 'aps_search' AND c.cfgname = 'spanish_unaccent'")->fetchColumn());
		$this->assertSame(0, (int)$app->query("SELECT count(*) FROM pg_tables WHERE tablename LIKE 'oc\\_buscador%'")->fetchColumn());
	}

	public function testDownMigrationRefusesWhenFileStateHasRowsUnlessForced(): void {
		// Own database: the drop is destructive.
		$name = 'bd_t_down_' . bin2hex(random_bytes(3));
		self::admin('nextcloud')->exec("CREATE DATABASE $name OWNER nextcloud");
		try {
			self::connect('postgres', 'dev', $name)->exec('CREATE EXTENSION unaccent');
			$app = self::connect('nextcloud', 'dev', $name);
			foreach (SqlScript::up() as $st) {
				$app->exec($st);
			}
			$teardown = new Teardown($this->connection($app));
			$teardown->run(false);                                  // empty: allowed
			foreach (SqlScript::up() as $st) {
				$app->exec($st);
			}
			$app->exec("INSERT INTO aps_search.file_state (file_id, etag) VALUES (1, 'e')");
			try {
				$teardown->run(false);
				$this->fail('Expected refusal');
			} catch (RuntimeException $e) {
				$this->assertStringContainsString('refusing', $e->getMessage());
			}
			$this->assertSame(1, (int)$app->query('SELECT count(*) FROM aps_search.file_state')->fetchColumn());
			$teardown->run(true);
			$this->assertSame(0, (int)$app->query("SELECT count(*) FROM pg_namespace WHERE nspname = 'aps_search'")->fetchColumn());
		} finally {
			self::admin('nextcloud')->exec("DROP DATABASE IF EXISTS $name WITH (FORCE)");
		}
	}
}
