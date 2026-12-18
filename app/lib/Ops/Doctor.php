<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\BuscadorDocumental\Ops;

use OCA\BuscadorDocumental\Acl\ExclusionChecker;
use OCA\BuscadorDocumental\Db\IndexDb;
use OCA\BuscadorDocumental\Index\Outbox;
use OCA\BuscadorDocumental\Scope\Settings;
use OCA\BuscadorDocumental\Search\CandidateQuery;
use OCA\BuscadorDocumental\Search\EmbedClient;
use OCA\BuscadorDocumental\Search\ProbeFailed;
use OCA\BuscadorDocumental\Search\VecBackfill;
use OCP\Encryption\IManager;
use OCP\IAppConfig;
use OCP\IConfig;

/**
 * `occ buscador:doctor`: is the system healthy, and if not, what exactly. Each check is ok, warn or fail with its id, a short
 * detail made of words and numbers, and, for every outcome the administration page words in Spanish, an outcome code with the
 * numbers as separate values; no secret, address, model name, file name or text ever appears. Exit code 1 only on a fail.
 */
class Doctor {
	private const APP = 'buscador_documental';
	public const SCHEMA = 14;

	public function __construct(
		private IndexDb $db,
		private Settings $settings,
		private IAppConfig $appConfig,
		private IConfig $config,
		private EmbedClient $embed,
		private CandidateQuery $candidates,
		private ExclusionChecker $exclusion,
		private IManager $encryption,
	) {
	}

	/** @param list<array{id: string, status: string, detail: string}> $checks */
	public static function exitCode(array $checks): int {
		foreach ($checks as $c) {
			if ($c['status'] === 'fail') {
				return 1;
			}
		}
		return 0;
	}

	/** @return list<array{id: string, status: string, detail: string, code?: string, values?: array<string, int|string>}> */
	public function run(): array {
		$c = [];
		$ver = (int)$this->db->rows('SELECT schema_ver FROM aps_search.schema_meta')[0]['schema_ver'];
		$c[] = $this->check('schema', $ver === self::SCHEMA ? 'ok' : 'fail', $ver === self::SCHEMA ? "version $ver" : "version $ver, expected " . self::SCHEMA . ': enable the app again to migrate',
			code: $ver === self::SCHEMA ? null : 'schema_mismatch', values: ['found' => $ver, 'expected' => self::SCHEMA]);

		$roles = (int)$this->db->rows("SELECT count(*) AS n FROM pg_roles WHERE rolname IN ('bd_owner', 'bd_worker')")[0]['n'];
		$c[] = $this->check('database_roles', $roles === 2 ? 'ok' : 'fail', $roles === 2 ? 'bd_owner and bd_worker exist' : 'a database role is missing', code: $roles === 2 ? null : 'db_role_missing');
		$lim = $this->db->rows("SELECT r.rolconnlimit, coalesce(s.setconfig, '{}'::text[]) AS cfg FROM pg_roles r LEFT JOIN pg_db_role_setting s ON s.setrole = r.oid AND s.setdatabase = 0 WHERE r.rolname = 'bd_worker'");
		$cfg = $lim === [] ? '' : (string)$lim[0]['cfg'];
		$bounded = $lim !== [] && (int)$lim[0]['rolconnlimit'] > 0 && str_contains($cfg, 'statement_timeout=') && str_contains($cfg, 'temp_file_limit=');
		$c[] = $this->check('worker_role_limits', $bounded ? 'ok' : 'warn', $bounded ? 'the worker role has a connection limit, a statement timeout and a temp file limit' : 'the worker role is not bounded: an administrator should set CONNECTION LIMIT, statement_timeout and temp_file_limit on bd_worker (install guide)', code: $bounded ? null : 'worker_role_unbounded');
		$hasUnaccent = $this->db->rows("SELECT 1 FROM pg_extension WHERE extname = 'unaccent'") !== [];
		$c[] = $this->check('extension_unaccent', $hasUnaccent ? 'ok' : 'fail', $hasUnaccent ? 'installed' : 'missing: CREATE EXTENSION unaccent', code: $hasUnaccent ? null : 'extension_missing');

		$secretLen = strlen($this->appConfig->getValueString(self::APP, 'worker_secret', ''));
		$c[] = $this->check('worker_secret', $secretLen >= 32 ? 'ok' : 'fail', $secretLen >= 32 ? 'configured' : 'not configured or shorter than 32 characters', code: $secretLen >= 32 ? null : 'worker_secret_short');
		$tag = $this->exclusion->excludedTagIds() !== [];
		$c[] = $this->check('exclusion_tag', $tag ? 'ok' : 'fail', $tag ? 'exists' : 'missing: no folder can be excluded until it exists; occ tag:add rag-excluded public creates it', code: $tag ? null : 'exclusion_tag_missing');
		$sse = $this->encryption->isEnabled();
		$c[] = $this->check('server_encryption', $sse ? 'warn' : 'ok', $sse ? 'server-side encryption is on: the files it encrypts are skipped, so their content is not searchable' : 'off', code: $sse ? 'server_encryption_on' : null);

		$paused = $this->settings->isPaused();
		$c[] = $this->check('paused', $paused ? 'warn' : 'ok', $paused ? 'reading is paused: occ buscador:resume' : 'running', code: $paused ? 'reading_paused' : null);
		$c[] = $this->workerAlive($paused);

		$mode = $this->config->getAppValue('core', 'backgroundjobs_mode', 'ajax');
		$cron = $mode === 'cron';
		$c[] = $this->check('background_jobs', $cron ? 'ok' : 'warn', $cron ? 'cron' : "mode is $mode: use cron, the buscador's jobs need their time budget",
			code: $cron ? null : 'background_jobs_mode', values: ['mode' => $mode]);

		$o = $this->db->rows('SELECT count(*) FILTER (WHERE ' . Outbox::PARKED . ") AS parked,
			count(*) FILTER (WHERE processed_at IS NULL AND attempts < " . Outbox::MAX_ATTEMPTS . " AND created_at < now() - interval '1 hour') AS old FROM aps_search.outbox")[0];
		$stuck = ((int)$o['parked'] + (int)$o['old']) !== 0;
		$c[] = $this->check('outbox', $stuck ? 'warn' : 'ok', $stuck ? sprintf('%d parked after repeated failures, %d older than an hour', $o['parked'], $o['old']) : 'no stuck events',
			code: $stuck ? 'outbox_stuck' : null, values: ['parked' => (int)$o['parked'], 'old' => (int)$o['old']]);

		$age = $this->db->rows('SELECT extract(epoch FROM now() - min(acl_dirty_since)) AS s FROM aps_search.file_state WHERE acl_dirty')[0]['s'];
		$sec = $age === null ? 0 : (int)$age;
		$c[] = $this->check('permission_backlog', $sec > 6 * 3600 ? 'fail' : ($sec > 3600 ? 'warn' : 'ok'),
			$age === null ? 'none' : "oldest pending change is $sec seconds old", code: $age === null ? null : 'permission_backlog_age', values: ['seconds' => $sec]);

		$rules = (int)$this->db->rows('SELECT count(*) AS n FROM aps_search.scope_rule')[0]['n'];
		$last = $rules === 0 ? null : $this->db->rows('SELECT extract(epoch FROM now() - max(finished_at)) AS s FROM aps_search.reconcile_run WHERE finished_at IS NOT NULL')[0]['s'];
		if ($rules === 0) {
			$c[] = $this->check('reconciliation', 'ok', 'no scope rules, nothing to reconcile');
		} elseif ($last === null) {
			$c[] = $this->check('reconciliation', 'warn', 'never finished', code: 'reconciliation_never');
		} else {
			$c[] = $this->check('reconciliation', (int)$last > 36 * 3600 ? 'warn' : 'ok', sprintf('last finished %d hours ago', intdiv((int)$last, 3600)),
				code: (int)$last > 36 * 3600 ? 'reconciliation_stale' : null, values: ['hours' => intdiv((int)$last, 3600)]);
		}

		$window = $this->settings->get('work_window');
		if ($window !== null && $window !== '') {
			$tz = $this->settings->get('work_tz') ?: 'UTC';
			$usable = preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]-([01][0-9]|2[0-3]):[0-5][0-9]$/D', $window) === 1
				&& $this->db->rows('SELECT 1 FROM pg_timezone_names WHERE name = ?', [$tz]) !== [];
			$c[] = $this->check('night_window', $usable ? 'ok' : 'fail', $usable ? 'set and understood by the database' : 'the window or its time zone is not understood by the database, so it is ignored and heavy work runs at any hour: set it again with occ buscador:window set',
				code: $usable ? null : 'night_window_invalid');
		}

		return array_merge($c, $this->vectorChecks());
	}

	/** @return array{id: string, status: string, detail: string, code?: string, values?: array<string, int|string>} */
	private function workerAlive(bool $paused): array {
		$work = (int)$this->db->rows('SELECT count(*) AS n FROM aps_search.job')[0]['n'];
		$seen = $this->db->rows('SELECT extract(epoch FROM now() - max(at)) AS s FROM aps_search.worker_seen')[0]['s'];
		if ($work === 0 || $paused) {
			return $this->check('worker_alive', 'ok', $seen === null ? 'no worker has connected yet (nothing to do)' : sprintf('last seen %d seconds ago', (int)$seen));
		}
		if ($seen === null) {
			return $this->check('worker_alive', 'fail', "$work jobs wait and no worker has ever connected", code: 'worker_never_connected', values: ['jobs' => $work]);
		}
		return $this->check('worker_alive', (int)$seen > 600 ? 'fail' : 'ok', sprintf('%d jobs wait; a worker was last seen %d seconds ago', $work, (int)$seen),
			code: (int)$seen > 600 ? 'worker_stale' : null, values: ['jobs' => $work, 'seconds' => (int)$seen]);
	}

	/** @return list<array{id: string, status: string, detail: string, code?: string, values?: array<string, int|string>}> */
	private function vectorChecks(): array {
		$gens = $this->db->rows("SELECT gen, model, digest, state FROM aps_search.embedding_profile WHERE state IN ('building', 'ready', 'active') ORDER BY gen");
		if ($gens === []) {
			return [];
		}
		$out = [];
		$live = null;
		foreach ($gens as $g) {
			if ($g['state'] === 'active') {
				$live = $g;
			}
		}
		$g = $live ?? $gens[0];
		if ($this->appConfig->getValueString(self::APP, 'embed_url', '') === '') {
			$out[] = $this->check('embedding_endpoint', 'fail', 'no endpoint address is configured', code: 'embedding_unconfigured');
		} else {
			try {
				$now = $this->embed->currentDigest((string)$g['model'], 5000);
				$out[] = $now === (string)$g['digest']
					? $this->check('embedding_endpoint', 'ok', 'reachable, the model is the one the profile recorded')
					: $this->check('embedding_endpoint', 'fail', 'the model behind the tag changed since the profile was set: vectors would mix; set the profile up again', code: 'embedding_model_changed');
			} catch (ProbeFailed $e) {
				$out[] = match ($e->reason) {
					'model_not_found' => $this->check('embedding_endpoint', 'fail', 'the endpoint no longer has the model', code: 'embedding_model_missing'),
					default => $this->check('embedding_endpoint', 'warn', 'the endpoint did not answer: meaning-based search falls back to words', code: 'embedding_unreachable'),
				};
			}
		}
		$missing = 0;
		foreach ($gens as $row) {
			if ($row['state'] !== 'building') {
				$missing += !$this->candidates->hasAnnIndex((int)$row['gen']) ? 1 : 0;
			}
		}
		$out[] = $this->check('vector_index', $missing === 0 ? 'ok' : 'warn', $missing === 0 ? 'present' : "$missing generation(s) without the vector index: searches would scan everything; occ buscador:profile refresh builds it",
			code: $missing === 0 ? null : 'vector_index_missing', values: ['generations' => $missing]);
		// vec_state tells only the generation searches use; a building or ready one keeps its failures in vec_failure.
		$failed = (int)$this->db->rows('SELECT count(*) AS n FROM aps_search.file_state fs WHERE ' . VecBackfill::INDEXED . " AND (fs.vec_state = 'failed'
			OR EXISTS (SELECT 1 FROM aps_search.vec_failure f JOIN aps_search.embedding_profile e ON e.gen = f.gen AND e.state <> 'retired' WHERE f.file_id = fs.file_id))")[0]['n'];
		$out[] = $this->check('vector_failures', $failed === 0 ? 'ok' : 'warn', $failed === 0 ? 'none' : "$failed file(s) whose vectors were given up on: occ buscador:profile refresh --retry-failed",
			code: $failed === 0 ? null : 'vector_failures', values: ['files' => $failed]);
		return $out;
	}

	/**
	 * A row of the report. The detail stays English for `occ buscador:doctor` and its `--json` output; the outcome code and
	 * the values it carries are what the administration page words in Spanish, so no number is parsed out of a sentence.
	 *
	 * @param array<string, int|string> $values
	 * @return array{id: string, status: string, detail: string, code?: string, values?: array<string, int|string>}
	 */
	private function check(string $id, string $status, string $detail, ?string $code = null, array $values = []): array {
		$c = ['id' => $id, 'status' => $status, 'detail' => $detail];
		if ($code !== null) {
			$c['code'] = $code;
			$c['values'] = $values;
		}
		return $c;
	}
}
