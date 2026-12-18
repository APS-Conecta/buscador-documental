<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Search;

use OCA\BuscadorDocumental\Db\IndexDb;
use OCA\BuscadorDocumental\Scope\Settings;

/**
 * Housekeeping for the vector lane, run by a background job: queue indexed files that still lack vectors in every live
 * generation (a batch per tick, nothing while paused), measure coverage, and mark a building generation ready once enough of
 * the corpus is embedded. It never activates a generation: that is an administrator's command (ADR-0004, ADR-0014).
 * It never builds the vector index either: that needs the owner role, and `occ buscador:profile refresh` does it.
 */
class VecBackfill {
	/** A vector failure counts, and is retried, only while the file is indexed: `enqueue_vec_backfill` never queues a file whose text is `skipped`, so its vectors are out of reach until it is read again. */
	public const INDEXED = "text_state = 'indexed'";

	public function __construct(private IndexDb $db, private Settings $settings) {
	}

	/** @return array{queued: int, coverage: array<int, float>, ready: list<int>} */
	public function tick(int $batch): array {
		$paused = $this->settings->isPaused();
		$min = $this->minCoverage();
		$queued = 0;
		$coverage = [];
		$ready = [];
		foreach ($this->db->rows("SELECT gen, state FROM aps_search.embedding_profile WHERE state IN ('building', 'ready', 'active') ORDER BY gen") as $g) {
			$gen = (int)$g['gen'];
			try {
				if (!$paused) {
					$queued += (int)$this->db->rows('SELECT aps_search.enqueue_vec_backfill(?, ?) AS n', [$gen, $batch])[0]['n'];
				}
				$c = $this->db->rows('SELECT files, embedded FROM aps_search.vec_coverage(?)', [$gen])[0];
				$ratio = (int)$c['files'] === 0 ? 1.0 : (float)$c['embedded'] / (float)$c['files'];
				$coverage[$gen] = $ratio;
				$text = sprintf('%.4f', $ratio);
				$this->settings->set('vec_coverage_' . $gen, $text);
				if ($g['state'] === 'active') {
					$this->settings->set('vec_coverage', $text);
				}
				if ($g['state'] === 'building' && $ratio >= $min) {
					$this->db->rows('SELECT aps_search.mark_generation_ready(?)', [$gen]);
					$ready[] = $gen;
				}
			} catch (\Throwable) {
				continue;                                          // one generation's trouble must not stop the others; the next tick tries again
			}
		}
		return ['queued' => $queued, 'coverage' => $coverage, 'ready' => $ready];
	}

	/** @return int files put back in the queue: those the worker gave up on (see `occ buscador:profile refresh --retry-failed`) */
	public function retryFailed(): int {
		// An indexed file's failure records go with its state, so the next tick queues it again; a file that stopped being
		// indexed is left alone until it is read again. A SELECT, hence rows() and not execute().
		return (int)$this->db->rows("WITH d AS (DELETE FROM aps_search.vec_failure v WHERE EXISTS
			(SELECT 1 FROM aps_search.file_state fs WHERE fs.file_id = v.file_id AND " . self::INDEXED . ") RETURNING file_id),
		u AS (UPDATE aps_search.file_state SET vec_state = 'pending', updated_at = now() WHERE vec_state = 'failed' AND " . self::INDEXED . " RETURNING file_id)
		SELECT count(*) AS n FROM (SELECT file_id FROM d UNION SELECT file_id FROM u) x")[0]['n'];
	}

	private function minCoverage(): float {
		$v = $this->settings->get('semantic_min_coverage');
		return $v !== null && is_numeric($v) && (float)$v > 0.0 && (float)$v <= 1.0 ? (float)$v : VectorState::DEFAULT_MIN_COVERAGE;
	}
}
