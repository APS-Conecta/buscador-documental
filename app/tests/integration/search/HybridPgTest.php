<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Tests\integration\search;

use OCA\BuscadorDocumental\Db\IndexDb;
use OCA\BuscadorDocumental\Search\CandidateQuery;
use OCA\BuscadorDocumental\Search\Filters;
use OCA\BuscadorDocumental\Search\Glossary;
use OCA\BuscadorDocumental\Tests\integration\db\DbTestCase;
use PDO;

/** The three candidate legs against the real schema, with three-dimensional vectors. */
class HybridPgTest extends DbTestCase {
	private const SET = ['u:b', 'x:recheck', 'g:staff'];

	private function query(?PDO $session = null): CandidateQuery {
		return new CandidateQuery(new IndexDb($this->connection($session ?? $this->app())));
	}

	/** @return list<array{valid: bool, opclass: string}> the HNSW indexes of chunk_vec_1 */
	private function annIndexes(): array {
		return $this->app()->query("SELECT i.indisvalid AS valid, o.opcname AS opclass FROM pg_index i JOIN pg_class x ON x.oid = i.indexrelid
			JOIN pg_am am ON am.oid = x.relam JOIN pg_opclass o ON o.oid = i.indclass[0]
			WHERE i.indrelid = 'aps_search.chunk_vec_1'::regclass AND am.amname = 'hnsw'")->fetchAll(PDO::FETCH_ASSOC);
	}

	/**
	 * Another process, with plain connections: one holds an uncommitted vector write ("held"), waits until the index build queues
	 * behind it, then writes a vector from a second connection under a one-second lock timeout and commits the first. Its last
	 * line is "ok" or the second write's error.
	 *
	 * @return array{0: resource, 1: array<int, resource>}
	 */
	private function contendingWriters(int $heldChunk, int $heldFile, int $probeChunk, int $probeFile): array {
		$code = <<<'PHP'
			[$db, $heldChunk, $heldFile, $probeChunk, $probeFile] = array_map('strval', array_slice($argv, 1));
			$host = getenv('BD_PG_HOST') ?: '127.0.0.1';
			$connect = static fn (): PDO => new PDO("pgsql:host=$host;dbname=$db", 'nextcloud', 'dev', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
			$held = $connect();
			$held->beginTransaction();
			$held->exec("INSERT INTO aps_search.chunk_vec_1 (chunk_id, file_id, vec) VALUES ($heldChunk, $heldFile, '[1,0,0]')");
			echo "held\n";
			$watch = $connect();
			$until = microtime(true) + 10;
			while (microtime(true) < $until && $watch->query("SELECT 1 FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid() AND wait_event_type = 'Lock' AND query ILIKE '%index%'")->fetchColumn() === false) {
				usleep(20000);
			}
			$probe = $connect();
			$probe->exec("SET lock_timeout = '1s'");
			try {
				$probe->exec("INSERT INTO aps_search.chunk_vec_1 (chunk_id, file_id, vec) VALUES ($probeChunk, $probeFile, '[0,1,0]')");
				$outcome = 'ok';
			} catch (PDOException $e) {
				$outcome = $e->getMessage();
			}
			$held->commit();
			echo "$outcome\n";
			PHP;
		$proc = proc_open([PHP_BINARY, '-r', $code, '--', self::$dbName, (string)$heldChunk, (string)$heldFile, (string)$probeChunk, (string)$probeFile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$this->assertIsResource($proc);
		return [$proc, $pipes];
	}

	private function scopeArray(): string {
		return IndexDb::textArray(self::SET);
	}

	private function generation(): void {
		$app = $this->app();
		$app->exec("SELECT aps_search.create_generation(1, 'bge-m3', 'bge-m3:567m', 'sha256:abc', 3, 'f16', '', '', 8192)");
		$app->exec('SELECT aps_search.mark_generation_ready(1)');
		$app->exec('SELECT aps_search.activate_generation(1)');
	}

	/** @param list<string> $principals @param list<int> $ancestors */
	private function doc(int $id, array $principals, string $text, ?array $vec = null, string $mime = 'application/pdf', int $mtime = 100, array $ancestors = [1], int $chunk = 0, ?string $owner = null, ?float $conf = null): int {
		$a = $this->app();
		$a->prepare("INSERT INTO aps_search.file_acl (file_id, principals) VALUES (?, ?::text[]) ON CONFLICT DO NOTHING")->execute([$id, IndexDb::textArray($principals)]);
		$a->prepare("INSERT INTO aps_search.file_meta (file_id, name, mime, mtime, ancestors, owner) VALUES (?, ?, ?, ?, ?::bigint[], ?) ON CONFLICT DO NOTHING")
			->execute([$id, "f$id.pdf", $mime, $mtime, IndexDb::textArray(array_map('strval', $ancestors)), $owner]);
		$a->prepare('INSERT INTO aps_search.page (file_id, page_no, text, ocr_conf, source) VALUES (?, 1, ?, ?, ?) ON CONFLICT DO NOTHING')
			->execute([$id, $text, $conf, $conf === null ? 'layer' : 'ocr']);
		$s = $a->prepare('INSERT INTO aps_search.chunk (file_id, page_no, ord, text) VALUES (?, 1, ?, ?) RETURNING chunk_id');
		$s->execute([$id, $chunk, $text]);
		$chunkId = (int)$s->fetchColumn();
		if ($vec !== null) {
			$a->prepare('INSERT INTO aps_search.chunk_vec_1 (chunk_id, file_id, vec) VALUES (?, ?, ?::halfvec)')->execute([$chunkId, $id, '[' . implode(',', $vec) . ']']);
		}
		return $chunkId;
	}

	/** @return list<int> */
	private function files(array $rows): array {
		return array_map(static fn (array $r): int => (int)$r['file_id'], $rows);
	}

	/** Seeds files $from..$to as one chunk each, all with the same $text and $mime, readable by the test user; no page row (the chunk table needs none). */
	private function seedCorpus(int $from, int $to, string $text, string $mime): void {
		$a = $this->app();
		$a->exec("INSERT INTO aps_search.file_acl (file_id, principals) SELECT g, ARRAY['u:b'] FROM generate_series($from, $to) g");
		$a->prepare("INSERT INTO aps_search.file_meta (file_id, name, mime, mtime, ancestors) SELECT g, 'n', ?, 1, ARRAY[1]::bigint[] FROM generate_series($from, $to) g")->execute([$mime]);
		$a->prepare("INSERT INTO aps_search.chunk (file_id, page_no, ord, text) SELECT g, 1, 0, ? FROM generate_series($from, $to) g")->execute([$text]);
	}

	/** @return list<int> the files of the strict keyword pass for $q with the shipped glossary, sorted */
	private function strictWithGlossary(string $q): array {
		$glossary = Glossary::fromFile(__DIR__ . '/../../../lib/Search/glossary.json');
		$files = $this->files($this->query()->exacta($q, $glossary->pairs($q), $this->scopeArray(), new Filters(), 10, relax: false)[0]);
		sort($files);
		return $files;
	}

	public function testSignificadoRanksByCosineDistanceAndKeepsOneChunkPerFile(): void {
		$this->generation();
		$this->doc(1, ['u:b'], 'cercano', [1, 0, 0]);
		$best = $this->doc(2, ['u:b'], 'medio uno', [0.7, 0.7, 0], chunk: 0);
		$this->doc(2, ['u:b'], 'medio dos', [0, 1, 0], chunk: 1);
		$this->doc(3, ['u:b'], 'lejano', [-1, 0, 0]);
		$rows = $this->query()->significado([1, 0.1, 0], 1, $this->scopeArray(), new Filters(), 10, true);
		$this->assertSame([1, 2, 3], $this->files($rows));
		$this->assertSame($best, (int)$rows[1]['chunk_id'], 'the closer of the two chunks of file 2');
	}

	public function testCentroidIsTheMeanOfAFilesChunkVectorsAndNullWithoutVectors(): void {
		$this->generation();
		$this->doc(1, ['u:b'], 'uno', [1, 0, 0], chunk: 0);
		$this->doc(1, ['u:b'], 'dos', [0, 1, 0], chunk: 1);
		$this->doc(2, ['u:b'], 'sin vectores');
		$q = $this->query();
		$this->assertEqualsWithDelta([0.5, 0.5, 0.0], $q->centroid(1, 1), 0.001);
		$this->assertNull($q->centroid(2, 1));
		$this->assertNull($q->centroid(99, 1));
	}

	public function testThePrefilterApplies(): void {
		$this->generation();
		$this->doc(1, ['u:other'], 'ajeno', [1, 0, 0]);
		$this->doc(2, ['g:staff'], 'grupo', [1, 0, 0]);
		$this->doc(3, ['x:recheck'], 'sin modelar', [1, 0, 0]);
		$q = $this->query();
		$this->assertSame([2, 3], $this->files($q->significado([1, 0, 0], 1, $this->scopeArray(), new Filters(), 10, true)));
		$this->assertSame([], $this->files($q->exacta('ajeno', [], $this->scopeArray(), new Filters(), 10)[0]), 'keyword leg too');
	}

	public function testExactaUsesAlternativesAndRelaxesToOrWhenTheStrictPassIsThin(): void {
		$this->doc(1, ['u:b'], 'informe del Resumen Estadístico Mensual de junio');
		$this->doc(2, ['u:b'], 'hemoglobina glicosilada del paciente');
		$q = $this->query();
		$this->assertSame([], $this->files($q->exacta('REM', [], $this->scopeArray(), new Filters(), 10)[0]));
		$this->assertSame([1], $this->files($q->exacta('REM', [['rem', 'resumen estadistico mensual']], $this->scopeArray(), new Filters(), 10)[0]));
		$this->assertSame([], $this->files($q->exacta('hemoglobina inexistente', [], $this->scopeArray(), new Filters(), 10, relax: false)[0]), 'strict AND finds nothing');
		$this->assertSame([2], $this->files($q->exacta('hemoglobina inexistente', [], $this->scopeArray(), new Filters(), 10, relax: true)[0]), 'OR relaxation finds it');
	}

	public function testAGlossaryAlternativeReplacesOnlyTheWordsItStandsFor(): void {
		$this->doc(1, ['u:b'], 'protocolo PSCV vigente');
		$this->doc(2, ['u:b'], 'programa de salud cardiovascular');
		$this->doc(3, ['u:b'], 'protocolo del programa de salud cardiovascular');
		$this->doc(4, ['u:b'], 'informe PSCV trimestral');
		$this->doc(5, ['u:b'], 'informe del resumen estadístico mensual de junio');
		$this->doc(6, ['u:b'], 'resumen estadístico mensual de mayo');
		$this->doc(7, ['u:b'], 'informe CESFAM de junio');
		$this->doc(8, ['u:b'], 'CESFAM de mayo');
		$this->assertSame([1, 3], $this->strictWithGlossary('protocolo pscv'), 'the expansion stands for pscv, protocolo is still required');
		$this->assertSame([2, 4], $this->strictWithGlossary('pscv -protocolo'), 'the exclusion applies to the expansion too');
		$this->assertSame([1], $this->strictWithGlossary('"protocolo pscv"'), 'the phrase holds for every form');
		$this->assertSame([5], $this->strictWithGlossary('REM de junio'));
		$this->assertSame([7], $this->strictWithGlossary('informe del centro de salud familiar de junio'), 'a multi-word expansion inside a longer query');
	}

	public function testAnExcludedWordIsNeverASearchedWord(): void {
		$this->doc(1, ['u:b'], 'protocolo PSCV vigente');
		$this->doc(2, ['u:b'], 'programa de salud cardiovascular');
		$this->doc(3, ['u:b'], 'protocolo del programa de salud cardiovascular');
		$this->doc(4, ['u:b'], 'informe PSCV trimestral');
		$this->doc(5, ['u:b'], 'informe del resumen estadístico mensual de junio');
		$this->doc(6, ['u:b'], 'resumen estadístico mensual de mayo');
		$this->doc(7, ['u:b'], 'informe CESFAM de junio');
		$this->doc(8, ['u:b'], 'CESFAM de mayo');
		$this->doc(9, ['u:b'], 'informe de diabetes');
		$this->doc(10, ['u:b'], 'diabetes tipo dos');
		$this->doc(11, ['u:b'], 'informe del centro');
		$q = $this->query();
		$set = $this->scopeArray();
		$ranked = function (string $query, array $pairs, ?bool $relax = null) use ($q, $set): array {
			$files = $this->files($q->exacta($query, $pairs, $set, new Filters(), 10, $relax)[0]);
			sort($files);
			return $files;
		};
		$pscv = [['pscv', 'programa de salud cardiovascular']];
		$rem = [['rem', 'resumen estadistico mensual']];
		$this->assertSame([2, 4], $ranked('pscv -protocolo', $pscv), 'the OR relaxation never searches the excluded word (files 1 and 3 hold it)');
		$this->assertSame([7], $ranked('junio -REM', $rem), 'an excluded key also keeps its expansion out of the relaxation (5 and 6 hold it)');
		$this->assertSame([4, 5, 7, 11], $ranked('informe -diabetes', []), 'one positive word alone leaves no relaxed pass to add the excluded one back');
		$this->assertSame([5, 6, 7, 8, 9, 10, 11], $ranked('-pscv', $pscv, false), 'the whole-query alternative never stands for an excluded span, and the negation covers the expansion');
		$this->assertSame([1, 2, 3, 4, 5, 7], $ranked('pscv junio -rem', [$pscv[0], $rem[0]]), 'an alternative whose words are excluded stays out of the OR (file 6 matches it alone)');
	}

	public function testNestedAndHyphenatedGlossarySpansKeepTheirExpansion(): void {
		$this->doc(1, ['u:b'], 'control EMPAM del adulto mayor');
		$this->doc(2, ['u:b'], 'codigo clasificacion internacional de enfermedades 10 version asignado');
		$this->assertSame([1], $this->strictWithGlossary('control del examen de medicina preventiva del adulto mayor'), 'the longest of the nested expansions (emp, empa, empam)');
		$this->assertSame([2], $this->strictWithGlossary('codigo CIE-10 asignado'), 'a typed CIE-10 is a phrase, and cie alone is a shorter key');
	}

	public function testAnAlternativeForTheWholeQueryStillStandsForIt(): void {
		$this->doc(1, ['u:b'], 'paciente con lupus eritematoso sistémico');
		$this->assertSame([1], $this->strictWithGlossary('LES'), 'les is a stopword: its own tsquery is empty');
	}

	public function testFiltersNarrowEveryLeg(): void {
		$this->generation();
		$this->doc(1, ['u:b'], 'glucosa pdf', [1, 0, 0], 'application/pdf', 100, [1, 5]);
		$this->doc(2, ['u:b'], 'glucosa imagen', [1, 0, 0], 'image/png', 200, [1, 6]);
		$this->doc(3, ['u:b'], 'glucosa texto', [1, 0, 0], 'text/plain', 300, [1, 5, 7]);
		$q = $this->query();
		$cases = [
			'type' => [new Filters(mimes: ['application/pdf']), [1]],
			'types' => [new Filters(mimes: ['application/pdf', 'image/png']), [1, 2]],
			'from' => [new Filters(from: 150), [2, 3]],
			'to' => [new Filters(to: 150), [1]],
			'range' => [new Filters(from: 150, to: 250), [2]],
			'folder' => [new Filters(folderId: 5), [1, 3]],
			'folder and type' => [new Filters(mimes: ['text/plain'], folderId: 5), [3]],
		];
		foreach ($cases as $name => [$f, $want]) {
			$kw = $this->files($q->exacta('glucosa', [], $this->scopeArray(), $f, 10)[0]);
			$vec = $this->files($q->significado([1, 0, 0], 1, $this->scopeArray(), $f, 10, true));
			sort($kw);
			sort($vec);
			$this->assertSame($want, $kw, "keyword: $name");
			$this->assertSame($want, $vec, "vector: $name");
		}
	}

	public function testFiltersApplyBeforeThePreLimitSoARestrictiveFilterStillFindsOldMatches(): void {
		$this->doc(1, ['u:b'], 'hemoglobina antigua', null, 'application/pdf');
		$this->seedCorpus(100, 10150, 'hemoglobina reciente', 'image/png');
		$q = $this->query();
		[$unfiltered, $full] = $q->exacta('hemoglobina', [], $this->scopeArray(), new Filters(), 20000);
		$this->assertNotContains(1, $this->files($unfiltered), 'unfiltered: only the newest 10 000 chunks are ranked');
		$this->assertTrue($full, 'and the caller learns that older matches were left out (either window: 2 000 or 10 000)');
		[$pdf, $full] = $q->exacta('hemoglobina', [], $this->scopeArray(), new Filters(mimes: ['application/pdf']), 10);
		$this->assertSame([1], $this->files($pdf), 'the filter runs before the pre-limit');
		$this->assertFalse($full, 'one match does not fill the window');
		$this->app()->exec('ANALYZE aps_search.chunk');                           // both words of the next query are now known to be common
		$this->assertTrue($q->exacta('hemoglobina reciente', [], $this->scopeArray(), new Filters(), 100, relax: true)[1], 'relaxed pass, every word common: the 2 000 window is full');
		$this->assertFalse($q->exacta('antigua inexistente', [], $this->scopeArray(), new Filters(), 100, relax: true)[1], 'relaxed pass led by a rare word: one match in the 10 000 window');
	}

	public function testTheAnnPathAgreesWithTheExactPathOnASmallCorpus(): void {
		$this->generation();
		mt_srand(7);
		for ($i = 1; $i <= 60; $i++) {
			$this->doc($i, ['u:b'], "doc $i", [mt_rand(-100, 100) / 100, mt_rand(-100, 100) / 100, mt_rand(1, 100) / 100]);
		}
		$q = $this->query();
		$q->buildIndex(1);
		$this->assertTrue($q->hasAnnIndex(1));
		$exact = $this->files($q->significado([0.3, -0.2, 0.9], 1, $this->scopeArray(), new Filters(), 10, true));
		$ann = $this->files($q->significado([0.3, -0.2, 0.9], 1, $this->scopeArray(), new Filters(), 10, false));
		$this->assertCount(10, $ann);
		$this->assertGreaterThanOrEqual(9, count(array_intersect($exact, $ann)), 'ANN recall on 60 vectors');
	}

	public function testBuildIndexLeavesOneValidHnswIndexAndTheSessionRoleAsItWas(): void {
		$this->generation();
		$this->doc(1, ['u:b'], 'uno', [1, 0, 0]);
		$session = $this->app();
		$q = $this->query($session);
		$this->assertTrue($q->buildIndex(1));
		$this->assertSame([['valid' => true, 'opclass' => 'halfvec_cosine_ops']], $this->annIndexes());
		$this->assertTrue((bool)$session->query('SELECT current_user = session_user')->fetchColumn(), 'the owner role is given back');
		$this->assertFalse($q->buildIndex(1), 'nothing to do once the index exists');
	}

	public function testWritesToTheGenerationContinueWhileItsIndexIsBuilt(): void {
		$this->generation();
		$held = $this->doc(1, ['u:b'], 'uno');
		$probe = $this->doc(2, ['u:b'], 'dos');
		[$proc, $pipes] = $this->contendingWriters($held, 1, $probe, 2);
		$started = fgets($pipes[1]);
		if ($started !== "held\n") {
			$this->fail('the writer process did not start: ' . stream_get_contents($pipes[2]));
		}
		$built = $this->query()->buildIndex(1);
		$outcome = trim((string)stream_get_contents($pipes[1]));
		$errors = (string)stream_get_contents($pipes[2]);
		proc_close($proc);
		$this->assertSame('ok', $outcome, 'a write during the build waited for it ' . $errors);
		$this->assertTrue($built);
		$this->assertSame([['valid' => true, 'opclass' => 'halfvec_cosine_ops']], $this->annIndexes());
	}

	public function testAnInvalidIndexLeftByAFailedBuildCountsAsMissingAndIsReplaced(): void {
		$this->generation();
		$this->doc(1, ['u:b'], 'uno', [1, 0, 0]);
		$q = $this->query();
		$q->buildIndex(1);
		self::connect('postgres', 'dev', self::$dbName)->exec("UPDATE pg_index SET indisvalid = false WHERE indexrelid = 'aps_search.chunk_vec_1_hnsw'::regclass");
		$this->assertFalse($q->hasAnnIndex(1), 'an interrupted concurrent build leaves an index the planner does not use');
		$this->assertTrue($q->buildIndex(1));
		$this->assertSame([['valid' => true, 'opclass' => 'halfvec_cosine_ops']], $this->annIndexes());
	}

	public function testAccessibleFilesCountsStopAtTheCapAndHonourFilters(): void {
		for ($i = 1; $i <= 30; $i++) {
			$this->doc($i, $i % 2 ? ['u:b'] : ['u:z'], "t $i", null, $i <= 10 ? 'application/pdf' : 'text/plain');
		}
		$q = $this->query();
		$this->assertSame(15, $q->accessibleFiles($this->scopeArray(), new Filters(), 100));
		$this->assertSame(5, $q->accessibleFiles($this->scopeArray(), new Filters(mimes: ['application/pdf']), 100));
		$this->assertSame(4, $q->accessibleFiles($this->scopeArray(), new Filters(), 3), 'capped at limit + 1');
	}

	public function testAnUnknownGenerationIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->query()->significado([1, 0, 0], 99, $this->scopeArray(), new Filters(), 10, true);
	}

	public function testTheVectorIsInertEvenIfItWasForged(): void {
		$this->generation();
		$this->doc(1, ['u:b'], 'x', [1, 0, 0]);
		$this->expectException(\InvalidArgumentException::class);
		$this->query()->significado([1, 0, NAN], 1, $this->scopeArray(), new Filters(), 10, true);
	}

	public function testThePropiedadFilterSplitsMineFromSharedInEveryLeg(): void {
		$this->generation();
		$this->doc(1, ['u:b'], 'glucosa mia', [1, 0, 0], owner: 'b');
		$this->doc(2, ['u:b'], 'glucosa de a compartida', [1, 0, 0], owner: 'a');
		$this->doc(3, ['u:b', 'g:team'], 'glucosa de carpeta de equipo', [1, 0, 0], owner: null);
		$q = $this->query();
		foreach ([['mine', [1]], ['shared', [2, 3]]] as [$which, $want]) {
			$f = (new Filters(owner: $which))->forUser('b', 60.0);
			$kw = $this->files($q->exacta('glucosa', [], $this->scopeArray(), $f, 10)[0]);
			$vec = $this->files($q->significado([1, 0, 0], 1, $this->scopeArray(), $f, 10, true));
			sort($kw);
			sort($vec);
			$this->assertSame($want, $kw, "keyword $which");
			$this->assertSame($want, $vec, "vector $which");
		}
	}

	public function testTheUncertainFilterKeepsOnlyChunksOnLowConfidencePages(): void {
		$this->generation();
		$this->doc(1, ['u:b'], 'glucosa en pagina nitida', [1, 0, 0], conf: 95.0);
		$this->doc(2, ['u:b'], 'glucosa en pagina borrosa', [1, 0, 0], conf: 41.0);
		$this->doc(3, ['u:b'], 'glucosa con capa de texto', [1, 0, 0]);
		$q = $this->query();
		$f = (new Filters(uncertain: true))->forUser('b', 60.0);
		$this->assertSame([2], $this->files($q->exacta('glucosa', [], $this->scopeArray(), $f, 10)[0]));
		$this->assertSame([2], $this->files($q->significado([1, 0, 0], 1, $this->scopeArray(), $f, 10, true)));
		$strict = (new Filters(uncertain: true))->forUser('b', 30.0);
		$this->assertSame([], $this->files($q->exacta('glucosa', [], $this->scopeArray(), $strict, 10)[0]), 'the threshold is the caller\'s setting');
	}

	public function testTheExactScanCountIgnoresTheChunkLevelFilter(): void {
		$this->doc(1, ['u:b'], 'a', null, conf: 10.0, owner: 'b');
		$this->doc(2, ['u:b'], 'b', null, conf: 99.0, owner: 'b');
		$f = (new Filters(owner: 'mine', uncertain: true))->forUser('b', 60.0);
		$this->assertSame(2, $this->query()->accessibleFiles($this->scopeArray(), $f, 100), 'only the file-level part narrows the cheap count');
	}

	public function testTheRelaxationDropsVeryCommonTermsAndBothPlansAgree(): void {
		$a = $this->app();
		for ($i = 1; $i <= 60; $i++) {                                          // 'comunisimo' is in every chunk: far above the common share
			$this->doc($i, ['u:b'], $i === 7 ? 'comunisimo rarisimo' : 'comunisimo relleno ' . $i);   // vectors are optional in doc()
		}
		$a->exec('ANALYZE aps_search.chunk');
		$q = $this->query();
		$onlyRare = $this->files($q->exacta('comunisimo rarisimo', [], $this->scopeArray(), new Filters(), 100, relax: true)[0]);
		$this->assertSame([7], $onlyRare, 'the very common word is left out of the OR, so only the rare one decides');
		$broad = $this->query();
		$broad->narrowFiles = 0;                                               // the plan for readers of many files
		$this->assertSame($onlyRare, $this->files($broad->exacta('comunisimo rarisimo', [], $this->scopeArray(), new Filters(), 100, relax: true)[0]));
		$this->assertSame($this->files($q->exacta('comunisimo', [], $this->scopeArray(), new Filters(), 100, relax: false)[0]), $this->files($broad->exacta('comunisimo', [], $this->scopeArray(), new Filters(), 100, relax: false)[0]));
	}

	public function testTheOrRelaxationJoinsAtMostTwelvePositiveWords(): void {
		$this->doc(1, ['u:b'], 'palabraunica');
		$twelve = implode(' ', [...array_map(static fn (int $i): string => "inexistente$i", range(1, 11)), 'palabraunica']);
		$thirteen = "inexistentecero $twelve";
		$q = $this->query();
		$this->assertSame([1], $this->files($q->exacta($twelve, [], $this->scopeArray(), new Filters(), 10, relax: true)[0]), 'the twelfth word joins the OR');
		$this->assertSame([], $this->files($q->exacta($thirteen, [], $this->scopeArray(), new Filters(), 10, relax: true)[0]), 'the thirteenth word stays out: at most MAX_RELAX_TERMS words join');
	}

	public function testTheOrRelaxationSearchesTheLexemesTheIndexStoresForADottedNumber(): void {
		$this->doc(1, ['u:b'], 'Decreto 21.719');
		$this->doc(2, ['u:b'], 'artículo 21 del reglamento');
		$q = $this->query();
		$files = $this->files($q->exacta('ley 21.719', [], $this->scopeArray(), new Filters(), 10, relax: true)[0]);
		sort($files);
		$this->assertSame([1], $files, 'the whole 21.719 lexeme matches, a standalone 21 does not');
	}

	public function testTheOrRelaxationSearchesARutAsTheIndexStoresIt(): void {
		$this->doc(1, ['u:b'], 'rut 12.345.678-9 del titular');
		$this->doc(2, ['u:b'], 'folio 12.345.678 pagado');
		$this->doc(3, ['u:b'], 'expediente 12 345 678');
		$q = $this->query();
		$files = $this->files($q->exacta('12.345.678-9', [], $this->scopeArray(), new Filters(), 10, relax: true)[0]);
		sort($files);
		$this->assertSame([1, 2], $files, '12.345.678 is one lexeme and -9 another, as the index stores them');
	}

	public function testTheRelaxedQueryNeverTakesUserPunctuationAsTsquerySyntax(): void {
		$this->doc(1, ['u:b'], 'Decreto 21.719');
		$q = $this->query();
		$files = $this->files($q->exacta('ley & 21.719 | (anexo) !: "x y"', [], $this->scopeArray(), new Filters(), 10, relax: true)[0]);
		sort($files);
		$this->assertSame([1], $files, 'the operators are separators to the parser, and the number stays whole');
	}

	public function testTheOrRelaxationSearchesAQueryHoldingAUrlWithAPort(): void {
		$this->doc(1, ['u:b'], 'ley de tránsito');
		$q = $this->query();
		$files = $this->files($q->exacta('ley https://x.com:8080/p', [], $this->scopeArray(), new Filters(), 10, relax: true)[0]);
		sort($files);
		$this->assertSame([1], $files, 'a lexeme holding the parser\'s own syntax (the : of a port) joins the OR as a quoted term, so the cast raises no syntax error and the word ley still finds its document');
	}

	public function testTheOrRelaxationSearchesEachLexemeInTheFormTheIndexStores(): void {
		$this->doc(1, ['u:b'], 'moreno del paciente');   // 'moreno' stems to 'moren'; folding 'moren' again gives 'mor'
		$q = $this->query();
		$files = $this->files($q->exacta('moreno inexistente', [], $this->scopeArray(), new Filters(), 10, relax: true)[0]);
		sort($files);
		$this->assertSame([1], $files, 'the lexeme moren is joined as stored, not folded a second time to mor');
	}

	public function testAMultiWordGlossarySpanStillJoinsTheOrRelaxation(): void {
		$this->doc(1, ['u:b'], 'cesfam norte');   // matches only the alternative, none of the query's own lexemes
		$pairs = [['centro de salud familiar', 'cesfam']];
		$q = $this->query();
		$files = $this->files($q->exacta('protocolo centro de salud familiar inexistente', $pairs, $this->scopeArray(), new Filters(), 10, relax: true)[0]);
		sort($files);
		$this->assertSame([1], $files, 'the pair matches the query by its folded words, not by its lexemes');
	}

	public function testTheSearchPlanIsChosenFromThePositiveWordsAlone(): void {
		$this->seedCorpus(1, 2500, 'informe relleno', 'application/pdf');
		$this->doc(2501, ['u:b'], 'informe rarisimo');
		$this->app()->exec('ANALYZE aps_search.chunk');                // 'informe' is in every chunk (common), 'rarisimo' in one
		[$rows, $full] = $this->query()->exacta('informe -rarisimo', [], $this->scopeArray(), new Filters(), 100, relax: false);
		$this->assertNotContains(2501, $this->files($rows), 'the excluded word keeps its file out of the strict pass');
		$this->assertTrue($full, 'the positive word alone decides the plan: the common-word window (2 000 of the 2 500 matches) is full');
	}
}
