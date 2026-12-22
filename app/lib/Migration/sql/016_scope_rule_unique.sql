-- schema_ver 13: at most one scope_rule per (kind, file_id), a NULL file_id (the all_groupfolders rule) counting as
-- equal (issue 123). Two concurrent occ buscador:scope:add runs could both pass a check-then-insert gap and leave two
-- rules, so one Excluir left the folder in scope. The DELETE folds duplicates first, keeping the lowest id, because the
-- unique index cannot exist while two rows hold the same key. Idempotent: it runs after 015 on a fresh install and
-- alone on a schema_ver 12 instance (SqlScript::upgradeStep(13)). bd_owner owns every object.
SET ROLE bd_owner;
-- @@
SET search_path = aps_search, pg_catalog;
-- @@
DELETE FROM scope_rule a USING scope_rule b
	WHERE a.id > b.id AND a.kind = b.kind AND a.file_id IS NOT DISTINCT FROM b.file_id;
-- @@
CREATE UNIQUE INDEX IF NOT EXISTS scope_rule_kind_file_id_uq ON scope_rule (kind, file_id) NULLS NOT DISTINCT;
-- @@
UPDATE schema_meta SET schema_ver = 13 WHERE schema_ver < 13;
-- @@
RESET search_path;      -- Nextcloud keeps using this connection: leave the session as it was found
-- @@
RESET ROLE;
