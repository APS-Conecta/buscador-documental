-- schema_ver 12: the fallback notice code page 1 of a search produced, so every cursor page reports the same notice (issue 103).
-- The snapshot keeps the code, never the Spanish text: the message is derived where the notice is built. Idempotent: it runs
-- after 014 on a fresh install and alone on a schema_ver 11 instance (SqlScript::upgradeStep(12)). bd_owner owns every object.
SET ROLE bd_owner;
-- @@
SET search_path = aps_search, pg_catalog;
-- @@
ALTER TABLE search_snapshot ADD COLUMN IF NOT EXISTS notice_code text;
-- @@
UPDATE schema_meta SET schema_ver = 12 WHERE schema_ver < 12;
-- @@
RESET search_path;      -- Nextcloud keeps using this connection: leave the session as it was found
-- @@
RESET ROLE;
