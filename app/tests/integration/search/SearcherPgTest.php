<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Tests\integration\search;

use OCA\BuscadorDocumental\Acl\PrincipalResolver;
use OCA\BuscadorDocumental\Db\IndexDb;
use OCA\BuscadorDocumental\Scope\Settings;
use OCA\BuscadorDocumental\Search\CandidateQuery;
use OCA\BuscadorDocumental\Search\Cursor;
use OCA\BuscadorDocumental\Search\EmbedClient;
use OCA\BuscadorDocumental\Search\Glossary;
use OCA\BuscadorDocumental\Search\HitBuilder;
use OCA\BuscadorDocumental\Search\Searcher;
use OCA\BuscadorDocumental\Search\SearchRequest;
use OCA\BuscadorDocumental\Search\SnapshotStore;
use OCA\BuscadorDocumental\Search\VectorState;
use OCA\BuscadorDocumental\Tests\integration\db\DbTestCase;
use OCA\BuscadorDocumental\Tests\unit\Search\Doubles\ScriptedRecheck;
use OCA\BuscadorDocumental\Tests\unit\Search\Doubles\TreeChecker;
use OCP\Files\Node;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/** The whole search path on the real schema; only the Nextcloud node layer and the embedding endpoint are scripted. */
class SearcherPgTest extends DbTestCase {
	/** @var array<int, list<Node>> */
	private array $nodes = [];
	private ?array $queryVector = [1.0, 0.0, 0.0];
	private ScriptedRecheck $recheck;

	private function node(string $name, string $etag = 'e1'): Node {
		$n = $this->createMock(Node::class);
		$n->method('isReadable')->willReturn(true);
		$n->method('getName')->willReturn($name);
		$n->method('getEtag')->willReturn($etag);
		$n->method('getPath')->willReturn('/b/files/Informes/' . $name);
		$n->method('getMTime')->willReturn(1760000000);
		$owner = $this->createMock(\OCP\IUser::class);
		$owner->method('getDisplayName')->willReturn('Ana Pérez');
		$n->method('getOwner')->willReturn($owner);
		return $n;
	}

	private function db(): IndexDb {
		return new IndexDb($this->connection($this->app()));
	}

	private function boot(): void {
		$a = $this->app();
		$a->exec("SELECT aps_search.create_generation(1, 'bge-m3', 'bge-m3:567m', 'sha256:abc', 3, 'f16', '', '', 8192)");
		$a->exec('SELECT aps_search.mark_generation_ready(1)');
		$a->exec('SELECT aps_search.activate_generation(1)');
		$s = new Settings($this->db());
		$s->set('semantic_enabled', '1');
		$s->set('vec_coverage', '1');
	}

	private function doc(int $id, array $principals, string $text, array $vec, string $mime = 'application/pdf', int $mtime = 100, string $etag = 'e1'): void {
		$a = $this->app();
		$a->prepare("INSERT INTO aps_search.file_state (file_id, etag, text_state) VALUES (?, ?, 'indexed')")->execute([$id, $etag]);
		$a->prepare('INSERT INTO aps_search.file_acl (file_id, principals) VALUES (?, ?::text[])')->execute([$id, IndexDb::textArray($principals)]);
		$a->prepare('INSERT INTO aps_search.file_meta (file_id, name, mime, mtime, ancestors) VALUES (?, ?, ?, ?, ARRAY[1]::bigint[])')->execute([$id, "f$id.pdf", $mime, $mtime]);
		$a->prepare("INSERT INTO aps_search.page (file_id, page_no, text, source) VALUES (?, 1, ?, 'layer')")->execute([$id, $text]);
		$c = $a->prepare('INSERT INTO aps_search.chunk (file_id, page_no, ord, text) VALUES (?, 1, 0, ?) RETURNING chunk_id');
		$c->execute([$id, $text]);
		$a->prepare('INSERT INTO aps_search.chunk_vec_1 (chunk_id, file_id, vec) VALUES (?, ?, ?::halfvec)')->execute([(int)$c->fetchColumn(), $id, '[' . implode(',', $vec) . ']']);
		$this->nodes[$id] ??= [$this->node("f$id.pdf", $etag)];
	}

	private function searcher(): Searcher {
		$db = $this->db();
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(\OCP\IUser::class));
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getUserGroupIds')->willReturn([]);
		$settings = new Settings($db);
		$embed = $this->createMock(EmbedClient::class);
		$embed->method('embedQuery')->willReturnCallback(fn () => $this->queryVector);
		$tree = array_fill_keys(array_keys($this->nodes), 9000) + [9000 => -1];
		$this->recheck = ScriptedRecheck::make($this->nodes, TreeChecker::make($tree, [[3, 'rag-excluded']], []));
		return new Searcher(
			$db, new PrincipalResolver($users, $groups), new CandidateQuery($db), $this->recheck, new HitBuilder($db),
			new Glossary([['key' => 'rem', 'expansion' => 'resumen estadistico mensual', 'ambiguous' => false]]),
			$embed, new VectorState($db, $settings), new SnapshotStore($db), new Cursor('secret-for-the-test'), $this->createMock(LoggerInterface::class),
		);
	}

	private function req(array $o = []): SearchRequest {
		return SearchRequest::fromArray($o + ['query' => 'hemoglobina glicosilada']);
	}

	/** @param list<array<string, mixed>> $hits @return list<array<string, mixed>> the identity part of each hit */
	private function base(array $hits): array {
		return array_map(static fn (array $h): array => array_intersect_key($h, ['file_id' => 1, 'title' => 1]), $hits);
	}

	/** @return list<int> */
	private function ids(array $out): array {
		return array_column($out['hits'], 'file_id');
	}

	public function testStalePrincipalsAndOtherPeoplesFilesNeverSurfaceInAnyMode(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'La hemoglobina glicosilada del paciente', [1, 0, 0]);
		$this->doc(2, ['u:b'], 'La hemoglobina glicosilada compartida y luego revocada', [0.9, 0.1, 0]);
		$this->doc(3, ['u:other'], 'La hemoglobina glicosilada de otra persona', [1, 0, 0]);
		$this->nodes[2] = [];                                                  // share revoked; file_acl was not touched
		foreach (['exacta', 'significado', 'mixta'] as $mode) {
			$s = $this->searcher();
			$out = $s->search('b', $this->req(['mode' => $mode]));
			$this->assertSame('ok', $out['status'], $mode);
			$this->assertSame([1], $this->ids($out), $mode);
			$this->assertSame(1, $out['page']['total'], "$mode: the stale file is not counted");
			$this->assertSame(1, $out['page']['to'], "$mode: and does not move the page position");
			$this->assertNull($out['cursors']['next'], $mode);
			$this->assertNull($out['cursors']['last'], $mode);
			$this->assertGreaterThanOrEqual(1, $this->recheck->dropped(), "$mode: the stale id reached the live recheck and was dropped");
			$this->assertNull($out['notice'], $mode);
		}
	}

	public function testAPermanentSkipPurgesTheRowsAndChangesNoSearchResult(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'La hemoglobina glicosilada del paciente', [1, 0, 0]);
		$this->doc(2, ['u:b'], 'La hemoglobina glicosilada compartida del paciente', [0.9, 0.1, 0]);
		$a = $this->app();
		$a->exec("UPDATE aps_search.file_state SET etag = 'e2', text_state = 'pending' WHERE file_id = 2");
		$a->exec("INSERT INTO aps_search.job (lane, file_id, idem_key) VALUES ('text', 2, '2:e2')");
		$c = $this->claim($this->worker());
		$this->assertSame(2, $c['file_id']);
		$this->giveUpTextJob($c, 'encrypted');           // a password is added: the new version is skipped for good
		$this->assertSame(0, (int)$a->query('SELECT count(*) FROM aps_search.page WHERE file_id = 2')->fetchColumn());
		$this->assertSame(0, (int)$a->query('SELECT count(*) FROM aps_search.chunk WHERE file_id = 2')->fetchColumn());
		$this->assertSame(0, (int)$a->query('SELECT count(*) FROM aps_search.chunk_vec_1 WHERE file_id = 2')->fetchColumn());
		foreach (['exacta', 'significado', 'mixta'] as $mode) {
			$out = $this->searcher()->search('b', $this->req(['mode' => $mode]));
			$this->assertSame('ok', $out['status'], $mode);
			$this->assertSame([1], $this->ids($out), "$mode: the skipped file stays out of the results");
			$this->assertSame(1, $out['page']['total'], $mode);
		}
	}

	public function testAnAccentedStopWordDoesNotKeepDocumentsOutOfTheResults(): void {
		$this->boot();
		// 26 documents match the strict form of the query (at or above THIN, so the OR relaxation never runs);
		// the last one holds the words without the stop word.
		for ($i = 1; $i <= 26; $i++) {
			$this->doc($i, ['u:b'], 'protocolo más actualizado del paciente', [1, 0, 0]);
		}
		$this->doc(27, ['u:b'], 'protocolo actualizado del paciente', [1, 0, 0]);
		foreach (['protocolo más actualizado', 'protocolo mas actualizado'] as $query) {
			$out = $this->searcher()->search('b', $this->req(['query' => $query]));
			$this->assertSame('ok', $out['status'], $query);
			$this->assertContains(27, $this->ids($out), $query);
			$this->assertSame(27, $out['page']['total'], $query);
		}
	}

	public function testAHitFoundOnlyByMeaningGetsTheStartOfTheChunkAndNoHighlight(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'Valor de azúcar en la sangre del paciente en ayunas durante el control', [1, 0, 0]);
		$out = $this->searcher()->search('b', $this->req(['query' => 'glicemia elevada', 'mode' => 'significado']));
		$this->assertSame([1], $this->ids($out));
		$hit = $out['hits'][0];
		$this->assertStringContainsString('azúcar', $hit['snippet']);
		$this->assertStringNotContainsString('<mark>', $hit['snippet']);
		$this->assertEqualsCanonicalizing(['file_id', 'title', 'heading', 'page_no', 'snippet', 'path', 'mtime', 'owner', 'uncertain'], array_keys($hit));
	}

	public function testAnUnreadableFileWithUnmodelledAccessChangesNothingTheCallerCanSee(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'hemoglobina glicosilada de b', [1, 0, 0]);
		$without = $this->searcher()->search('b', $this->req(['mode' => 'mixta']));
		$this->doc(2, ['u:other', 'x:recheck'], 'hemoglobina glicosilada de otra persona compartida con un círculo', [1, 0, 0]);
		$this->nodes[2] = [];                                                   // B cannot read it
		foreach (['exacta', 'significado', 'mixta'] as $mode) {
			$a = $this->searcher()->search('b', $this->req(['mode' => $mode]));
			$this->assertSame([1], $this->ids($a), $mode);
			$this->assertSame(1, $a['page']['total'], "$mode: the unreadable file is not counted");
			$this->assertSame(1, $a['page']['to'], "$mode: and does not move the page position");
			$this->assertNull($a['cursors']['next'], $mode);
		}
		$with = $this->searcher()->search('b', $this->req(['mode' => 'mixta']));
		$this->assertSame($without['page'], $with['page']);
		$this->assertSame($without['cursors'], $with['cursors']);
	}

	public function testWhileAnEditIsWaitingToBeReindexedOnlyTheTitleIsShown(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'hemoglobina glicosilada versión antigua', [1, 0, 0], etag: 'new');
		$this->app()->exec("UPDATE aps_search.file_state SET text_state = 'pending' WHERE file_id = 1");      // FileIndexer did this when the etag changed
		foreach (['exacta', 'mixta'] as $mode) {
			$out = $this->searcher()->search('b', $this->req(['mode' => $mode]));
			$this->assertSame([['file_id' => 1, 'title' => 'f1.pdf']], $this->base($out['hits']), $mode);
			$this->assertArrayNotHasKey('snippet', $out['hits'][0], $mode);
		}
	}

	public function testAChangedFileGetsItsTitleOnly(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'hemoglobina glicosilada', [1, 0, 0], etag: 'indexed-etag');
		$this->nodes[1] = [$this->node('f1.pdf', 'newer-etag')];
		$out = $this->searcher()->search('b', $this->req(['mode' => 'mixta']));
		$this->assertSame([['file_id' => 1, 'title' => 'f1.pdf']], $this->base($out['hits']));
		$this->assertArrayNotHasKey('snippet', $out['hits'][0]);
	}

	public function testTheGlossaryFindsTheLongFormFromTheAcronymAndTheWorkflowPagesThroughTheRealSnapshot(): void {
		$this->boot();
		for ($i = 1; $i <= 30; $i++) {
			$this->doc($i, ['u:b'], "informe del Resumen Estadístico Mensual número $i", [1, 0, 0], mtime: 1000 + $i);
		}
		$s = $this->searcher();
		$p1 = $s->search('b', $this->req(['query' => 'REM', 'page_size' => 25]));
		$this->assertCount(25, $p1['hits']);
		$this->assertSame(30, $p1['page']['total']);
		$this->assertFalse($p1['page']['capped'], 'every match was ranked: the total is exact');
		$p2 = $this->searcher()->search('b', $this->req(['query' => 'REM', 'cursor' => $p1['cursors']['next']]));
		$this->assertCount(5, $p2['hits']);
		$this->assertSame([], array_intersect($this->ids($p1), $this->ids($p2)));
		$this->assertCount(30, array_unique([...$this->ids($p1), ...$this->ids($p2)]));
		$newest = $this->searcher()->search('b', $this->req(['query' => 'REM', 'sort' => 'modified_desc']));
		$this->assertSame([30, 29, 28], array_slice($this->ids($newest), 0, 3));
	}

	public function testAFullKeywordWindowIsCappedWithFewerFilesThanTheReadableBound(): void {
		$a = $this->app();                                                      // one session: doc() opens one per file
		$a->exec("INSERT INTO aps_search.file_state (file_id, etag, text_state) SELECT g, 'e1', 'indexed' FROM generate_series(1, 60) g");
		$a->exec("INSERT INTO aps_search.file_acl (file_id, principals) SELECT g, ARRAY['u:b'] FROM generate_series(1, 60) g");
		$a->exec("INSERT INTO aps_search.file_meta (file_id, name, mime, mtime, ancestors) SELECT g, 'f' || g || '.pdf', 'application/pdf', 100, ARRAY[1]::bigint[] FROM generate_series(1, 60) g");
		$a->exec("INSERT INTO aps_search.page (file_id, page_no, text, source) SELECT g, 1, 'hemoglobina glicosilada', 'layer' FROM generate_series(1, 60) g");
		// 10 050 matching chunks over 60 files: more than the 10 000 newest the keyword leg ranks for a reader of few files.
		$a->exec("INSERT INTO aps_search.chunk (file_id, page_no, ord, text) SELECT 1 + g % 60, 1, g / 60, 'hemoglobina glicosilada de control ' || g FROM generate_series(0, 10049) g");
		for ($i = 1; $i <= 60; $i++) {
			$this->nodes[$i] = [$this->node("f$i.pdf")];
		}
		$p1 = $this->searcher()->search('b', $this->req(['mode' => 'exacta']));
		$this->assertSame([60, true], [$p1['page']['total'], $p1['page']['capped']], 'older matches were never ranked: the list is incomplete');
		$p2 = $this->searcher()->search('b', $this->req(['mode' => 'exacta', 'cursor' => $p1['cursors']['next']]));
		$this->assertSame([60, true], [$p2['page']['total'], $p2['page']['capped']], 'the next page reads the flag from the stored snapshot');
	}

	public function testFiltersApplyInEveryMode(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'hemoglobina glicosilada pdf', [1, 0, 0], 'application/pdf', 1760000000);
		$this->doc(2, ['u:b'], 'hemoglobina glicosilada imagen', [1, 0, 0], 'image/png', 1760000100);
		foreach (['exacta', 'significado', 'mixta'] as $mode) {
			$out = $this->searcher()->search('b', $this->req(['mode' => $mode, 'filters' => ['types' => ['imagen'], 'modified_from' => '1970-01-01']]));
			$this->assertSame([2], $this->ids($out), $mode);
		}
	}

	public function testWhenTheModelIsDownTheKeywordResultsStillComeBack(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'hemoglobina glicosilada', [1, 0, 0]);
		$this->queryVector = null;
		$out = $this->searcher()->search('b', $this->req(['mode' => 'mixta']));
		$this->assertSame([1], $this->ids($out));
		$this->assertSame('semantic_failed', $out['notice']['code']);
	}

	public function testCursorPagesKeepTheFallbackNoticeThroughTheStoredSnapshot(): void {
		$this->boot();
		for ($i = 1; $i <= 30; $i++) {
			$this->doc($i, ['u:b'], "hemoglobina glicosilada número $i", [1, 0, 0], mtime: 1000 + $i);
		}
		$this->queryVector = null;
		$s = $this->searcher();
		$p1 = $s->search('b', $this->req(['mode' => 'significado', 'page_size' => 25]));
		$this->assertSame('semantic_failed', $p1['notice']['code']);
		$this->assertCount(25, $p1['hits']);
		$this->assertSame(30, $p1['page']['total']);
		$p2 = $this->searcher()->search('b', $this->req(['mode' => 'significado', 'cursor' => $p1['cursors']['next']]));
		$this->assertCount(5, $p2['hits'], 'the cursor page lists the keyword fallback hits 26 to 30');
		$this->assertSame($p1['notice'], $p2['notice'], 'the next page reads the notice code page 1 stored in the snapshot');
		$last = $this->searcher()->search('b', $this->req(['mode' => 'significado', 'cursor' => $p1['cursors']['last']]));
		$this->assertSame($p1['notice'], $last['notice']);
	}

	public function testSemanticModesNeedTheValidationFlagAndCoverage(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'hemoglobina glicosilada', [1, 0, 0]);
		(new Settings($this->db()))->set('semantic_enabled', '0');
		$out = $this->searcher()->search('b', $this->req(['mode' => 'significado']));
		$this->assertSame('semantic_unavailable', $out['notice']['code']);
		$this->assertSame([1], $this->ids($out));
		$this->assertFalse($this->searcher()->modes()[1]['enabled']);
		$this->assertSame(['semantic' => false, 'reason' => 'not_validated', 'coverage' => 1.0], $this->searcher()->readiness(), 'the page learns only the aggregate state');
	}

	public function testTheFolderFilterOnlyAcceptsFoldersThePersonCanRead(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'hemoglobina glicosilada', [1, 0, 0]);          // its ancestors are [1]; node 1 is readable in this fixture
		$this->app()->exec('UPDATE aps_search.file_meta SET ancestors = ARRAY[1, 4242]::bigint[] WHERE file_id = 1');   // 4242: the owner's folder, not readable here
		$ok = $this->searcher()->search('b', $this->req(['mode' => 'exacta', 'filters' => ['folder_id' => 1]]));
		$this->assertSame([1], $this->ids($ok));
		$probe = $this->searcher()->search('b', $this->req(['mode' => 'exacta', 'filters' => ['folder_id' => 4242]]));
		$this->assertSame([], $this->ids($probe), 'an unreadable folder id answers like a folder with no matches');
		$this->assertSame('ok', $probe['status']);
	}

	public function testTheUncertainFlagIsNotRevealedWhenTheSnippetIsWithheld(): void {
		$this->boot();
		$this->nodes[1] = [$this->node('f1.pdf', 'newer')];
		$this->doc(1, ['u:b'], 'hemoglobina glicosilada borrosa', [1, 0, 0], etag: 'older');   // the index holds an older version than the node: no snippet
		$this->app()->exec("UPDATE aps_search.page SET ocr_conf = 20, source = 'ocr' WHERE file_id = 1");
		$hit = $this->searcher()->search('b', $this->req(['mode' => 'exacta']))['hits'][0];
		$this->assertArrayNotHasKey('snippet', $hit);
		$this->assertFalse($hit['uncertain'], 'what the page said about its reading is content, withheld with the snippet');
	}

	public function testHitsCarryPathDateOwnerAndTheUncertainFlagFromTheNodeTheCallerMayRead(): void {
		$this->boot();
		$this->doc(1, ['u:b'], 'hemoglobina glicosilada nitida', [1, 0, 0]);
		$this->doc(2, ['u:b'], 'hemoglobina glicosilada borrosa', [0.9, 0.1, 0]);
		$this->app()->exec("UPDATE aps_search.page SET ocr_conf = 41, source = 'ocr' WHERE file_id = 2");
		$this->app()->exec("UPDATE aps_search.page SET ocr_conf = 95, source = 'ocr' WHERE file_id = 1");
		$byId = [];
		foreach ($this->searcher()->search('b', $this->req(['mode' => 'exacta']))['hits'] as $h) {
			$byId[$h['file_id']] = $h;
		}
		$this->assertSame(['/Informes/f1.pdf', 1760000000, 'Ana Pérez', false], [$byId[1]['path'], $byId[1]['mtime'], $byId[1]['owner'], $byId[1]['uncertain']]);
		$this->assertTrue($byId[2]['uncertain']);
	}

	public function testThePropiedadAndUncertainFiltersWorkEndToEndAndNeverCountUnreadableFiles(): void {
		$this->boot();
		$a = $this->app();
		$this->doc(1, ['u:b'], 'hemoglobina glicosilada mia', [1, 0, 0]);
		$this->doc(2, ['u:b'], 'hemoglobina glicosilada de otra persona', [1, 0, 0]);
		$this->doc(3, ['u:other'], 'hemoglobina glicosilada ajena', [1, 0, 0]);
		$a->exec("UPDATE aps_search.file_meta SET owner = 'b' WHERE file_id = 1");
		$a->exec("UPDATE aps_search.file_meta SET owner = 'a' WHERE file_id IN (2, 3)");
		$a->exec("UPDATE aps_search.page SET ocr_conf = 30, source = 'ocr' WHERE file_id = 2");
		foreach (['exacta', 'significado', 'mixta'] as $mode) {
			$this->assertSame([1], $this->ids($this->searcher()->search('b', $this->req(['mode' => $mode, 'filters' => ['owner' => 'mine']]))), "$mode mine");
			$this->assertSame([2], $this->ids($this->searcher()->search('b', $this->req(['mode' => $mode, 'filters' => ['owner' => 'shared']]))), "$mode shared: file 3 is not b's to see");
			$this->assertSame([2], $this->ids($this->searcher()->search('b', $this->req(['mode' => $mode, 'filters' => ['uncertain' => true]]))), "$mode uncertain");
		}
	}

	public function testAStatementTimeoutIsRecognisedByItsSqlStateAndLeavesTheConnectionUsable(): void {
		$db = $this->db();
		$e = null;
		try {
			$db->withTimeout(1, fn () => $db->rows('SELECT pg_sleep(1)'));
		} catch (\Throwable $caught) {
			$e = $caught;
		}
		$this->assertNotNull($e);
		$this->assertTrue(IndexDb::timedOut($e));
		$this->assertSame(1, (int)$db->rows('SELECT 1 AS one')[0]['one'], 'the timed-out transaction was rolled back');
	}
}
