<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Migration;

use OCP\IDBConnection;
use OCP\Migration\IOutput;
use RuntimeException;
use Throwable;

/**
 * Splits a versioned .sql file into statements. The separator is a line holding only `-- @@`, because function
 * bodies contain semicolons and PDO's pgsql driver cannot prepare several statements at once.
 */
final class SqlScript {
	public const SEPARATOR = '-- @@';

	/** The step file that takes an instance to each schema_ver above 1 (the S3 step creates schema 2). */
	private const STEPS = [
		2 => '004_s3.sql', 3 => '005_s4.sql', 4 => '006_s5.sql', 5 => '007_s6.sql', 6 => '009_give_up_guard.sql',
		7 => '010_vec_failure.sql', 8 => '011_snapshot_capped.sql', 9 => '012_server_encrypted.sql', 10 => '013_low_disk.sql',
		11 => '014_folded_stopwords.sql', 12 => '015_snapshot_notice.sql', 13 => '016_scope_rule_unique.sql', 14 => '017_skip_purge.sql',
	];

	/** @return list<string> */
	public static function statements(string $sql): array {
		$out = [];
		foreach (preg_split('/^-- @@[ \t]*$/m', $sql) ?: [] as $part) {
			$part = trim($part);
			if ($part !== '' && !self::onlyComments($part)) {
				$out[] = $part;
			}
		}
		return $out;
	}

	/** @return list<string> */
	public static function load(string $name): array {
		$path = __DIR__ . '/sql/' . $name;
		$sql = @file_get_contents($path);
		if ($sql === false) {
			throw new RuntimeException('Missing SQL step ' . $name);
		}
		return self::statements($sql);
	}

	/** @return list<string> the up steps in order */
	public static function up(): array {
		$all = [];
		foreach (['000_preflight.sql', '001_schema.sql', '002_functions.sql', '003_roles.sql', '004_s3.sql', '005_s4.sql', '006_s5.sql', '007_s6.sql', '008_vec_index.sql', '009_give_up_guard.sql', '010_vec_failure.sql', '011_snapshot_capped.sql', '012_server_encrypted.sql', '013_low_disk.sql', '014_folded_stopwords.sql', '015_snapshot_notice.sql', '016_scope_rule_unique.sql', '017_skip_purge.sql'] as $f) {
			array_push($all, ...self::load($f));
		}
		return $all;
	}

	/** @return list<string> what an instance at schema_ver $ver - 1 needs: that version's step alone (it is idempotent) */
	public static function upgradeStep(int $ver): array {
		return self::load(self::STEPS[$ver] ?? throw new RuntimeException('No upgrade step to schema ' . $ver));
	}

	/**
	 * Brings an instance up to schema $target, one atomic step per schema version. Does nothing without schema_meta (the
	 * first migration creates it) or at a schema_ver of $target or more.
	 */
	public static function upgradeTo(IDBConnection $db, IOutput $output, int $target): void {
		$current = $db->executeQuery('SELECT schema_ver FROM aps_search.schema_meta')->fetchOne();
		if ($current === false || (int)$current >= $target) {
			return;
		}
		for ($ver = (int)$current + 1; $ver <= $target; $ver++) {
			self::runAtomically($db, self::upgradeStep($ver));
		}
		$output->info('aps_search upgraded to schema ' . $target);
	}

	/**
	 * Runs the statements all-or-nothing: PostgreSQL DDL is transactional, so a failure halfway leaves no half-built
	 * schema behind and the administrator can fix the cause and enable the app again.
	 *
	 * @param list<string> $statements
	 */
	public static function runAtomically(IDBConnection $db, array $statements): void {
		$db->beginTransaction();
		try {
			foreach ($statements as $statement) {
				$db->executeStatement($statement);
			}
			$db->commit();
		} catch (Throwable $e) {
			$db->rollBack();
			throw $e;
		}
	}

	private static function onlyComments(string $part): bool {
		foreach (explode("\n", $part) as $line) {
			$line = trim($line);
			if ($line !== '' && !str_starts_with($line, '--')) {
				return false;
			}
		}
		return true;
	}
}
