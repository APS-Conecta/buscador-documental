-- schema_ver 14: a permanent text-lane skip purges the file's extracted text. fail_job's text branch deletes the file's page
-- and chunk rows when it writes text_state = 'skipped' (issue 85), so plaintext read before a password or server-side
-- encryption was added leaves the index and every later backup; the vectors follow the chunks by ON DELETE CASCADE (005).
-- The same step deletes the rows files already skipped still hold. Idempotent: it runs after 016 on a fresh install and
-- alone on a schema_ver 13 instance (SqlScript::upgradeStep(14)). bd_owner owns every object.
SET ROLE bd_owner;
-- @@
SET search_path = aps_search, pg_catalog;
-- @@
-- fail_job: as in 012, but a permanent text-lane skip deletes the file's page and chunk rows; grants and owner are kept by REPLACE.
CREATE OR REPLACE FUNCTION aps_search.fail_job(p_job_id bigint, p_lease_epoch bigint, p_reason text, p_retryable boolean)
RETURNS void
LANGUAGE plpgsql SECURITY DEFINER
SET search_path = aps_search, pg_catalog, pg_temp
AS $$
DECLARE
	j job%ROWTYPE;
BEGIN
	IF p_reason IS NULL OR p_reason NOT IN ('encrypted', 'server_encrypted', 'too_large', 'corrupt', 'unsupported', 'ocr_failed', 'timeout',
			'internal', 'unsafe', 'embed_failed', 'model_mismatch') THEN
		RAISE EXCEPTION 'invalid reason' USING ERRCODE = 'BD001';
	END IF;
	SELECT * INTO j FROM job WHERE id = p_job_id FOR UPDATE;
	IF NOT FOUND OR j.lease_epoch <> p_lease_epoch OR j.lease_until IS NULL OR j.lease_until <= clock_timestamp() THEN
		RAISE EXCEPTION 'stale_lease' USING ERRCODE = 'BD001';
	END IF;
	IF (j.lane = 'vec' AND p_reason NOT IN ('embed_failed', 'model_mismatch', 'internal', 'timeout'))
		OR (j.lane <> 'vec' AND p_reason IN ('embed_failed', 'model_mismatch')) THEN
		RAISE EXCEPTION 'invalid reason' USING ERRCODE = 'BD001';
	END IF;
	IF p_retryable AND j.attempts < 5 THEN
		UPDATE job SET lease_until = NULL, claimed_by = NULL,
			not_before = clock_timestamp() + make_interval(mins => power(2, j.attempts)::int)
			WHERE id = p_job_id;
		RETURN;
	END IF;
	-- Job row first, then file_state, as write_result takes them. The lock holds the etag until the bookkeeping below is done.
	PERFORM 1 FROM file_state WHERE file_id = j.file_id AND etag IS NOT DISTINCT FROM j.claimed_etag FOR UPDATE;
	IF FOUND THEN
		IF j.lane = 'vec' THEN
			INSERT INTO vec_failure (file_id, gen)
				SELECT j.file_id, j.gen WHERE EXISTS (SELECT 1 FROM embedding_profile e WHERE e.gen = j.gen AND e.state <> 'retired')
				ON CONFLICT DO NOTHING;
			UPDATE file_state SET vec_state = 'failed', updated_at = now() WHERE file_id = j.file_id
				AND (j.gen = (SELECT e.gen FROM embedding_profile e WHERE e.state = 'active')
					OR NOT EXISTS (SELECT 1 FROM embedding_profile e WHERE e.state = 'active'));
		ELSE
			UPDATE file_state SET text_state = 'skipped', skip_reason = p_reason, updated_at = now()
				WHERE file_id = j.file_id;
			-- The skip is permanent, so the version's text leaves with it (issue 85); vectors follow the chunks by cascade.
			DELETE FROM page WHERE file_id = j.file_id;
			DELETE FROM chunk WHERE file_id = j.file_id;
		END IF;
	END IF;
	DELETE FROM job WHERE id = p_job_id;
END
$$;
-- @@
-- What the old text branch left behind: the rows of files already skipped, and with them every backup's copy.
DELETE FROM page WHERE file_id IN (SELECT file_id FROM file_state WHERE text_state = 'skipped');
-- @@
DELETE FROM chunk WHERE file_id IN (SELECT file_id FROM file_state WHERE text_state = 'skipped');
-- @@
UPDATE schema_meta SET schema_ver = 14 WHERE schema_ver < 14;
-- @@
RESET search_path;      -- Nextcloud keeps using this connection: leave the session as it was found
-- @@
RESET ROLE;
