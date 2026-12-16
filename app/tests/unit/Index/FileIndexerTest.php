<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Tests\unit\Index;

use OCA\BuscadorDocumental\Acl\ExclusionChecker;
use OCA\BuscadorDocumental\Acl\ExclusionUnavailable;
use OCA\BuscadorDocumental\Acl\FileFacts;
use OCA\BuscadorDocumental\Acl\FileFactsSource;
use OCA\BuscadorDocumental\Acl\PrincipalWriter;
use OCA\BuscadorDocumental\Db\IndexDb;
use OCA\BuscadorDocumental\Index\FileIndexer;
use PHPUnit\Framework\TestCase;

class FileIndexerTest extends TestCase {
	private function indexer(?FileFacts $facts, ExclusionChecker $ex, IndexDb $db): FileIndexer {
		$src = $this->createMock(FileFactsSource::class);
		$src->method('load')->willReturn($facts);
		return new FileIndexer($db, $src, $this->createMock(PrincipalWriter::class), $ex);
	}

	private function facts(): FileFacts {
		return new FileFacts(7, 'a.pdf', 'application/pdf', 1, 'e1', 'alice');
	}

	public function testExcludedFileIsRefusedAndNothingIsWritten(): void {
		$ex = $this->createMock(ExclusionChecker::class);
		$ex->method('isExcluded')->willReturn(true);
		$db = $this->createMock(IndexDb::class);
		$db->expects($this->never())->method('execute');
		$this->assertFalse($this->indexer($this->facts(), $ex, $db)->enqueue(7));
	}

	public function testMissingFileIsRefused(): void {
		$db = $this->createMock(IndexDb::class);
		$db->expects($this->never())->method('execute');
		$this->assertFalse($this->indexer(null, $this->createMock(ExclusionChecker::class), $db)->enqueue(7));
	}

	public function testExclusionUnavailableFailsClosedWithoutWrites(): void {
		$ex = $this->createMock(ExclusionChecker::class);
		$ex->method('isExcluded')->willThrowException(new ExclusionUnavailable('tag service down'));
		$db = $this->createMock(IndexDb::class);
		$db->expects($this->never())->method('execute');
		$this->expectException(ExclusionUnavailable::class);
		$this->indexer($this->facts(), $ex, $db)->enqueue(7);
	}

	public function testMacOsSidecarNamesAreRefusedAndNothingIsWritten(): void {
		$ex = $this->createMock(ExclusionChecker::class);
		$ex->method('isExcluded')->willReturn(false);
		// macOS WebDAV clients upload AppleDouble metadata (._name) and Office lock stubs (~$name) with real MIME types;
		// discovery drops them before any state, meta, acl or job row exists (#30).
		foreach (['._Protocolo.pdf', '~$Informe.docx'] as $name) {
			$db = $this->createMock(IndexDb::class);
			$db->expects($this->never())->method('execute');
			$facts = new FileFacts(7, $name, 'application/pdf', 1, 'e1', 'alice');
			$this->assertFalse($this->indexer($facts, $ex, $db)->enqueue(7), $name);
		}
	}

	public function testNamesThatOnlyContainTheSidecarPrefixesStillIndex(): void {
		$ex = $this->createMock(ExclusionChecker::class);
		$ex->method('isExcluded')->willReturn(false);
		foreach (['x._nested.pdf', 'x~$nested.docx'] as $name) {
			$db = $this->createMock(IndexDb::class);
			$db->expects($this->exactly(4))->method('execute');
			$facts = new FileFacts(7, $name, 'application/pdf', 1, 'e1', 'alice');
			$this->assertTrue($this->indexer($facts, $ex, $db)->enqueue(7), $name);
		}
	}

	public function testAllowedFileWritesStateMetaAclAndJob(): void {
		$ex = $this->createMock(ExclusionChecker::class);
		$ex->method('isExcluded')->willReturn(false);
		$db = $this->createMock(IndexDb::class);
		$db->expects($this->exactly(4))->method('execute');
		$this->assertTrue($this->indexer($this->facts(), $ex, $db)->enqueue(7));
	}

	public function testFileMetaRecordsTheStorageSoUserDeletionCanFindTheFiles(): void {
		$ex = $this->createMock(ExclusionChecker::class);
		$ex->method('isExcluded')->willReturn(false);
		$calls = [];
		$db = $this->createMock(IndexDb::class);
		$db->method('execute')->willReturnCallback(function (string $sql, array $params = []) use (&$calls): int {
			$calls[] = [$sql, $params];
			return 1;
		});
		$facts = new FileFacts(7, 'a.pdf', 'application/pdf', 1, 'e1', 'alice', [], [], [], false, 42);
		$this->indexer($facts, $ex, $db)->enqueue(7);
		$meta = array_values(array_filter($calls, static fn (array $c): bool => str_contains($c[0], 'aps_search.file_meta')));
		$this->assertCount(1, $meta);
		$this->assertStringContainsString('storage_id', $meta[0][0]);
		$this->assertContains(42, $meta[0][1]);
	}
}
