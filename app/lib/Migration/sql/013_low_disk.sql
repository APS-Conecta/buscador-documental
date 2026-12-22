-- schema_ver 10: worker_note, the worker's own pause note (issue 30: the work volume below 1 GiB free stops claiming,
-- and the status report shows why). Idempotent: it runs after 012 on a fresh install and alone on a schema_ver 9
-- instance (SqlScript::upgradeStep(10)). bd_owner owns every object.
SET ROLE bd_owner;
-- @@
SET search_path = aps_search, pg_catalog;
-- @@
-- The note is a closed vocabulary ('low_disk'), not free text: settings may be read into logs and reports.
CREATE OR REPLACE FUNCTION aps_search.worker_note(p_note text)
RETURNS void
LANGUAGE plpgsql SECURITY DEFINER
SET search_path = aps_search, pg_catalog, pg_temp
AS $$
BEGIN
	IF p_note IS NULL OR p_note = '' THEN
		DELETE FROM settings WHERE key = 'worker_pause';
	ELSIF p_note = 'low_disk' THEN
		INSERT INTO settings (key, value) VALUES ('worker_pause', p_note)
			ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value;
	ELSE
		RAISE EXCEPTION 'invalid note' USING ERRCODE = 'BD001';
	END IF;
END
$$;
-- @@
GRANT EXECUTE ON FUNCTION aps_search.worker_note(text) TO bd_worker;
-- @@
UPDATE schema_meta SET schema_ver = 10 WHERE schema_ver < 10;
-- @@
RESET search_path;      -- Nextcloud keeps using this connection: leave the session as it was found
-- @@
RESET ROLE;
