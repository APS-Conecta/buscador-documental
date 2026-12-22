<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Tests\unit\Migration;

use OCA\BuscadorDocumental\Migration\SqlScript;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class SqlScriptTest extends TestCase {
	public function testSplitsOnSeparatorOnlyAndKeepsDollarBodies(): void {
		$sql = "-- header\nSELECT 1;\n-- @@\nCREATE FUNCTION f() AS \$\$ BEGIN PERFORM 1; END \$\$;\n-- @@\n-- just a comment\n-- @@\nSELECT 2;\n";
		$st = SqlScript::statements($sql);
		$this->assertCount(3, $st);
		$this->assertStringContainsString('PERFORM 1; END', $st[1]);
	}

	public function testTheS3StepIsPartOfAFreshInstallAndRunsAloneOnAnOlderSchema(): void {
		$up = implode("\n", SqlScript::up());
		$this->assertStringContainsString('CREATE TABLE IF NOT EXISTS outbox', $up);
		$only = SqlScript::upgradeStep(2);
		$this->assertStringContainsString('CREATE TABLE IF NOT EXISTS outbox', implode("\n", $only));
		$this->assertStringNotContainsString('CREATE TEXT SEARCH', implode("\n", $only), 'an upgrade must not recreate the S1 objects');
	}

	public function testUpStepsLoadAndPreflightComesFirst(): void {
		$up = SqlScript::up();
		$this->assertStringContainsString('bd_owner', $up[0]);
		$this->assertGreaterThan(20, count($up));
	}

	/** @return array{0: list<string>, 1: list<string>} the statements run and the messages shown for an instance at $schemaVer */
	private function upgradeFrom(?int $schemaVer, int $target): array {
		$ran = $info = [];
		$result = $this->createMock(\OCP\DB\IResult::class);
		$result->method('fetchOne')->willReturn($schemaVer ?? false);
		$db = $this->createMock(IDBConnection::class);
		$db->method('executeQuery')->willReturn($result);
		$db->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$ran) {
			$ran[] = $sql;
			return 0;
		});
		$output = $this->createMock(IOutput::class);
		$output->method('info')->willReturnCallback(static function ($m) use (&$info) {
			$info[] = $m;
		});
		SqlScript::upgradeTo($db, $output, $target);
		return [$ran, $info];
	}

	public function testUpgradeToRunsEveryMissingStepInOrderAndStopsAtTheTarget(): void {
		[$ran, $info] = $this->upgradeFrom(3, 6);
		$this->assertSame([...SqlScript::upgradeStep(4), ...SqlScript::upgradeStep(5), ...SqlScript::upgradeStep(6)], $ran);
		$this->assertSame(['aps_search upgraded to schema 6'], $info);
	}

	public function testUpgradeToDoesNothingAtOrAboveTheTargetOrWithoutSchemaMeta(): void {
		$this->assertSame([[], []], $this->upgradeFrom(6, 6));
		$this->assertSame([[], []], $this->upgradeFrom(null, 6));
	}
}
