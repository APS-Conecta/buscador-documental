<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Search;

use OCA\BuscadorDocumental\Acl\ExclusionUnavailable;
use OCA\BuscadorDocumental\Acl\PrincipalResolver;
use OCA\BuscadorDocumental\Db\IndexDb;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The search API (S4 design section 3): modes, filters, sorts and paging over one ranked candidate list.
 *
 * Page 1 ranks at most 1 000 files (best first, then sorted), rechecks them in that order against the live permissions and
 * stores the ids of at most LISTED files the caller can read; the pages go through that list by position. Every later page is
 * rechecked again and refilled from later positions when hits are dropped. The list holds ids only. The semantic modes fall back
 * to keyword search with a notice and never turn a model outage into an empty list.
 *
 * Result: status ok|too_many|unavailable|invalid_cursor|cursor_expired, message, notice (null or code + Spanish message),
 * hits (HitBuilder's detailed shape: file_id, title, path, mtime, owner, uncertain; heading, page_no, snippet when download is allowed), page (from, to, total, capped, size), cursors (first, prev, next, last; null when none).
 *
 * The vector leg reaches the fusion only within a calibrated distance ceiling and band; queries with precision operators
 * (a quoted phrase, a negated term) run the keyword leg alone in hybrid search.
 */
class Searcher {
	/** Files ranked and sorted on page 1. */
	public const CAP = 1000;
	/** Files the caller can read that page 1 stores, at most. */
	public const LISTED = 100;
	public const TIMEOUT_MS = 5000;
	/** Documents a similarity request lists, at most. */
	public const SIMILAR = 5;
	/** A vector hit farther than this cosine distance is no semantic match and never reaches the fusion (calibrated for normalized bge-m3 embeddings). */
	public const VECTOR_CEILING = 0.42;
	/** Of the hits under the ceiling, only those within this distance of the best one reach the fusion, so a mediocre tail cannot flood it. */
	public const VECTOR_BAND = 0.12;
	/** The Spanish text of each fallback notice code, one source for page 1 and the cursor pages: the snapshot keeps the code, never the text. */
	private const NOTICE_MESSAGES = [
		'semantic_unavailable' => 'La búsqueda por significado aún no está disponible; se muestran resultados por palabras.',
		'semantic_failed' => 'No se pudo calcular el significado de la consulta ahora; se muestran resultados por palabras.',
	];
	private const REFILL_ROUNDS = 5;

	public function __construct(
		private IndexDb $db,
		private PrincipalResolver $principals,
		private CandidateQuery $candidates,
		private Recheck $recheck,
		private HitBuilder $hits,
		private Glossary $glossary,
		private EmbedClient $embed,
		private VectorState $vectors,
		private SnapshotStore $snapshots,
		private Cursor $cursor,
		private LoggerInterface $logger,
	) {
	}

	/** @return list<array{mode: string, enabled: bool, reason: ?string}> */
	public function modes(): array {
		$a = $this->vectors->availability();
		return [
			['mode' => 'exacta', 'enabled' => true, 'reason' => null],
			['mode' => 'significado', 'enabled' => $a['semantic'], 'reason' => $a['reason']],
			['mode' => 'mixta', 'enabled' => $a['semantic'], 'reason' => $a['reason']],
		];
	}

	/** @return array{semantic: bool, reason: ?string, coverage: float} what the page tells people about the meaning search (aggregate only) */
	public function readiness(): array {
		$a = $this->vectors->availability();
		return ['semantic' => $a['semantic'], 'reason' => $a['reason'], 'coverage' => $a['coverage']];
	}

	/** @return array<string, mixed> */
	public function search(string $uid, SearchRequest $request): array {
		if ($request->isBlank()) {
			return $this->empty('ok', '');
		}
		try {
			$noticeCode = null;
			if ($request->cursor !== null) {
				$token = $this->cursor->read($request->cursor, $uid);
				if ($token === null) {
					return $this->empty('invalid_cursor', 'El cursor de paginación no es válido.');
				}
				$snap = $this->snapshots->load($token['qid'], $uid);
				if ($snap === null) {
					return $this->empty('cursor_expired', 'La búsqueda caducó. Vuelve a buscar.');
				}
				$qid = $token['qid'];
				$start = $token['pos'];
				$back = $token['back'];
				$accepted = null;
				$noticeCode = $snap['notice_code'];
			} else {
				// A folder id is only a filter for folders the person can read: otherwise the filter would tell them which folders
				// sit above a file shared with them.
				if ($request->filters->folderId !== null && $this->recheck->filter($uid, [$request->filters->folderId]) === []) {
					return $this->empty('ok', '');
				}
				[$files, $chunks, $noticeCode, $capped] = $this->db->withTimeout(self::TIMEOUT_MS, fn (): array => $this->rank($uid, $request));
				[$files, $chunks, $accepted] = $this->readableOnly($uid, $files, $chunks, $request->pageSize);
				$snap = ['file_ids' => $files, 'chunk_ids' => $chunks, 'capped' => $capped];
				$qid = $this->snapshots->save($uid, $files, $chunks, $capped, $noticeCode);
				$start = 0;
				$back = null;
			}
			return $this->page($uid, $request, $snap, $qid, $start, $back, $noticeCode, $accepted);
		} catch (ExclusionUnavailable $e) {
			$this->logger->warning('buscador_documental: exclusion state unavailable, search refused (' . get_class($e) . ')');
			return $this->empty('unavailable', 'La búsqueda no está disponible en este momento.');
		} catch (Throwable $e) {
			if (IndexDb::timedOut($e)) {
				return $this->empty('too_many', 'Demasiados resultados: acota la búsqueda con más términos.');
			}
			$this->logger->error('buscador_documental: search failed (' . get_class($e) . ')');
			return $this->empty('unavailable', 'La búsqueda no está disponible en este momento.');
		}
	}

	/**
	 * The files the caller can read nearest to the mean of a file's chunk vectors, within the distance ceiling, at most SIMILAR,
	 * with no embedding computed. Null when the caller cannot read the file.
	 *
	 * @return list<array<string, mixed>>|null hits of the same shape as the search's
	 */
	public function similar(string $uid, int $fileId): ?array {
		if ($this->recheck->filter($uid, [$fileId]) === []) {
			return null;
		}
		$gen = $this->vectors->activeProfile()['gen'] ?? null;
		$centroid = $gen === null ? null : $this->candidates->centroid($fileId, $gen);
		if ($centroid === null) {
			return [];
		}
		$near = $this->candidates->significado($centroid, $gen, IndexDb::textArray($this->principals->forUser($uid)), new Filters(), self::SIMILAR * 4, false);
		$near = array_filter($near, static fn (array $h): bool => $h['file_id'] !== $fileId && $h['d'] <= self::VECTOR_CEILING);
		$ok = $this->recheck->filter($uid, array_column($near, 'file_id'));
		$kept = array_slice(array_filter($near, static fn (array $h): bool => isset($ok[$h['file_id']])), 0, self::SIMILAR);
		return $this->hits->build('', [], array_map(static fn (array $h): array => [['chunk_id' => $h['chunk_id'], 'etag' => ''], $ok[$h['file_id']]], $kept), true);   // an empty etag: no snippet
	}

	/** @return array{0: list<int>, 1: list<int>, 2: ?string, 3: bool} files, chunks, notice code, capped */
	private function rank(string $uid, SearchRequest $r): array {
		$set = IndexDb::textArray($this->principals->forUser($uid));
		$filters = $r->filters->forUser($uid, $this->vectors->uncertainBelow());
		$mode = $r->mode;
		$noticeCode = null;
		$vector = null;
		$profile = null;
		// A precision operator (a quoted phrase, a negated term) asks for exact semantics the vector leg cannot honour: hybrid
		// search answers it with the keyword leg alone, without spending an embedding call.
		$operators = $mode === 'mixta' && self::precisionOperators($r->query);
		if ($mode !== 'exacta' && !$operators) {
			$a = $this->vectors->availability();
			$profile = $a['semantic'] ? $this->vectors->activeProfile() : null;
			if ($profile === null) {
				[$mode, $noticeCode] = ['exacta', 'semantic_unavailable'];
			} else {
				$vector = $this->embed->embedQuery($r->query, $profile, $this->vectors->embedTimeoutMs());
				if ($vector === null) {
					[$mode, $noticeCode] = ['exacta', 'semantic_failed'];
				}
			}
		}
		// Mixta keeps the keyword leg strict: the OR relaxation of plain keyword search only adds common-word noise that dilutes the
		// fusion, while the vector leg already covers the fuzzy matches (S4 evaluation: recall@10 0.67 with it, 0.79 without).
		[$keyword, $windowFull] = $mode === 'significado' ? [[], false] : $this->candidates->exacta($r->query, $this->glossary->pairs($r->query), $set, $filters, self::CAP, $mode === 'mixta' ? false : null);
		$semantic = [];
		if ($mode !== 'exacta' && !$operators) {
			$exact = !$this->candidates->hasAnnIndex($profile['gen'])
				|| $this->candidates->accessibleFiles($set, $filters, $this->vectors->exactScanFiles()) < $this->vectors->exactScanFiles();
			$semantic = $this->candidates->significado($vector, $profile['gen'], $set, $filters, self::CAP, $exact);
			// The gate guards the fusion, not the ranking: significado mode has no keyword leg to fall back on, so it keeps the
			// ranked top-k however far its hits are (the e2e stub's bag-of-word distances sit past the ceiling by design).
			if ($mode === 'mixta') {
				$semantic = self::gateVector($semantic);
			}
		}
		$ranked = match ($mode) {
			'exacta' => $keyword,
			'significado' => $semantic,
			default => Rrf::fuse([$keyword, $semantic], self::CAP),
		};
		$ranked = array_slice($ranked, 0, self::CAP);
		// Taken before the pre-store recheck on purpose: the list is incomplete either way; it only says a keyword window or the cap was reached.
		$capped = ($mode === 'exacta' && $windowFull) || count($ranked) >= self::CAP;
		if ($r->sort !== 'relevance') {
			$ranked = $this->sorted($ranked, $r->sort);
		}
		return [array_map(static fn (array $x): int => (int)$x['file_id'], $ranked), array_map(static fn (array $x): int => (int)$x['chunk_id'], $ranked), $noticeCode, $capped];
	}

	/**
	 * Distance gate before the fusion: a vector hit farther than VECTOR_CEILING is dropped, and of what is left only hits within
	 * VECTOR_BAND of the best distance survive, so a tail of mediocre matches cannot flood RRF. When nothing qualifies the leg is
	 * empty and hybrid search equals the keyword ranking.
	 *
	 * @param list<array{file_id: int, chunk_id: int, d: float}> $hits best first
	 * @return list<array{file_id: int, chunk_id: int}>
	 */
	private static function gateVector(array $hits): array {
		$near = array_values(array_filter($hits, static fn (array $h): bool => (float)$h['d'] <= self::VECTOR_CEILING));
		$best = $near === [] ? 0.0 : (float)$near[0]['d'];
		return array_map(static fn (array $h): array => ['file_id' => (int)$h['file_id'], 'chunk_id' => (int)$h['chunk_id']],
			array_values(array_filter($near, static fn (array $h): bool => (float)$h['d'] <= $best + self::VECTOR_BAND)));
	}

	/** Whether the query carries an operator the keyword leg honours exactly: a quoted phrase, or a term a leading minus sign negates. */
	private static function precisionOperators(string $query): bool {
		return preg_match('/"[^"]+"|(?:^|\s)-\S/u', $query) === 1;
	}

	/**
	 * The ranked list as page 1 stores it: walked in order through the live recheck, keeping the files it accepts (at most LISTED)
	 * with their chunk ids. The first batch is LISTED files, a later one what is still missing but at least a page. The hits,
	 * totals, positions and cursors of the stored list count only files the live recheck accepted here.
	 *
	 * @param list<int> $files @param list<int> $chunks
	 * @return array{0: list<int>, 1: list<int>, 2: array<int, RecheckResult>} the kept files, their chunks, their recheck results
	 */
	private function readableOnly(string $uid, array $files, array $chunks, int $size): array {
		$keptFiles = [];
		$keptChunks = [];
		$accepted = [];
		for ($pos = 0; $pos < count($files) && count($keptFiles) < self::LISTED; $pos += count($batch)) {
			$batch = array_slice($files, $pos, max(self::LISTED - count($keptFiles), $size));
			$ok = $this->recheck->filter($uid, $batch);
			foreach ($batch as $k => $id) {
				if (isset($ok[$id]) && count($keptFiles) < self::LISTED) {
					$keptFiles[] = $id;
					$keptChunks[] = $chunks[$pos + $k];
					$accepted[$id] = $ok[$id];
				}
			}
		}
		return [$keptFiles, $keptChunks, $accepted];
	}

	/** @param list<array<string, mixed>> $ranked @return list<array<string, mixed>> */
	private function sorted(array $ranked, string $sort): array {
		$ids = array_map(static fn (array $x): int => (int)$x['file_id'], $ranked);
		$meta = [];
		foreach ($this->db->rows('SELECT file_id, name, mtime FROM aps_search.file_meta WHERE file_id = ANY(?::bigint[])', [IndexDb::textArray(array_map('strval', $ids))]) as $m) {
			$meta[(int)$m['file_id']] = ['mtime' => (int)$m['mtime'], 'name' => Glossary::fold((string)$m['name'])];
		}
		usort($ranked, static function (array $a, array $b) use ($meta, $sort): int {
			$fa = (int)$a['file_id'];
			$fb = (int)$b['file_id'];
			return match ($sort) {
				'modified_desc' => [($meta[$fb]['mtime'] ?? 0), $fa] <=> [($meta[$fa]['mtime'] ?? 0), $fb],
				'modified_asc' => [($meta[$fa]['mtime'] ?? 0), $fa] <=> [($meta[$fb]['mtime'] ?? 0), $fb],
				'name_asc' => [($meta[$fa]['name'] ?? ''), $fa] <=> [($meta[$fb]['name'] ?? ''), $fb],
				default => [($meta[$fb]['name'] ?? ''), $fa] <=> [($meta[$fa]['name'] ?? ''), $fb],
			};
		});
		return $ranked;
	}

	/**
	 * @param array{file_ids: list<int>, chunk_ids: list<int>, capped: bool, notice_code: ?string} $snap
	 * @param ?string $noticeCode the fallback notice code page 1 ranked or the snapshot kept: every page reports the same notice
	 * @param ?array<int, RecheckResult> $accepted page 1's recheck results for the stored files; null on a cursor page
	 * @return array<string, mixed>
	 */
	private function page(string $uid, SearchRequest $r, array $snap, string $qid, int $start, ?int $back, ?string $noticeCode, ?array $accepted): array {
		$total = count($snap['file_ids']);
		$size = $r->pageSize;
		$pos = min($start, $total);
		$picked = [];
		for ($round = 0; $round < self::REFILL_ROUNDS && count($picked) < $size && $pos < $total; $round++) {
			$batch = range($pos, min($total, $pos + $size) - 1);
			$ok = $accepted ?? $this->recheck->filter($uid, array_map(static fn (int $i): int => $snap['file_ids'][$i], $batch));
			foreach ($batch as $i) {
				$pos = $i + 1;
				if (isset($ok[$snap['file_ids'][$i]])) {
					$picked[] = [$i, $ok[$snap['file_ids'][$i]]];
					if (count($picked) === $size) {
						break;
					}
				}
			}
		}
		$etags = [];
		if ($picked !== []) {
			$ids = array_map(static fn (array $p): int => $p[1]->fileId, $picked);
			foreach ($this->db->rows("SELECT file_id, etag FROM aps_search.file_state WHERE file_id = ANY(?::bigint[]) AND text_state = 'indexed'", [IndexDb::textArray(array_map('strval', $ids))]) as $row) {
				$etags[(int)$row['file_id']] = (string)$row['etag'];
			}
		}
		$survivors = array_map(static fn (array $p): array => [['chunk_id' => $snap['chunk_ids'][$p[0]], 'etag' => $etags[$p[1]->fileId] ?? ''], $p[1]], $picked);
		$hits = $survivors === [] ? [] : $this->hits->build($r->query, $this->glossary->alternatives($r->query), $survivors, true, $this->vectors->uncertainBelow());
		$lastStart = $total > 0 ? intdiv($total - 1, $size) * $size : 0;
		return [
			'status' => 'ok',
			'message' => '',
			'notice' => $noticeCode === null ? null : ['code' => $noticeCode, 'message' => self::NOTICE_MESSAGES[$noticeCode]],
			'hits' => $hits,
			'page' => ['from' => $hits === [] ? 0 : $start + 1, 'to' => $pos, 'total' => $total, 'capped' => $snap['capped'] || $total >= self::LISTED, 'size' => $size],
			'cursors' => [
				'first' => $start > 0 ? $this->cursor->make($qid, 0, $uid) : null,
				'prev' => $start > 0 ? $this->cursor->make($qid, $back ?? max(0, $start - $size), $uid) : null,
				'next' => $pos < $total ? $this->cursor->make($qid, $pos, $uid, $start) : null,
				'last' => $lastStart > $start && $lastStart >= $pos ? $this->cursor->make($qid, $lastStart, $uid) : null,
			],
		];
	}

	/** @return array<string, mixed> */
	private function empty(string $status, string $message): array {
		return [
			'status' => $status, 'message' => $message, 'notice' => null, 'hits' => [],
			'page' => ['from' => 0, 'to' => 0, 'total' => 0, 'capped' => false, 'size' => 0],
			'cursors' => ['first' => null, 'prev' => null, 'next' => null, 'last' => null],
		];
	}
}
