-- ts_config_ver 2 and schema_ver 11: a folded (unaccented) Spanish stop-word dictionary between unaccent and spanish_stem,
-- so the 77 accented Snowball stop words (mas, si, tambien, habia, tenia, sera, ...) are dropped whether the text carries
-- the tilde or not; the built-in list compares accented forms, but unaccent folds the token before spanish_stem sees it.
-- The step changes no table or function shape, but schema_ver still advances (013_low_disk.sql took 10) so the worker's
-- schema guard tracks the text search config: a dictionary change rewrites what tsv holds. Idempotent: it runs after 013
-- on a fresh install and alone on a schema_ver 10 instance (SqlScript::upgradeStep(11)). bd_owner owns every object.
-- The stop-word file db/tsearch_data/spanish_folded.stop must sit in $SHAREDIR/tsearch_data (the compose stacks mount it;
-- the install documentation gives the admin the copy step). Its 77 words are the accented entries of
-- $SHAREDIR/tsearch_data/spanish.stop, unaccent-folded, minus the seven whose folded form the list already holds unaccented
-- (el, esta, estas, este, mi, que, tu).
SET ROLE bd_owner;
-- @@
SET search_path = aps_search, pg_catalog;
-- @@
-- Accept = false reports a non-stop-word as unrecognized, so the token reaches spanish_stem and keeps its stem.
DO $$
BEGIN
	IF NOT EXISTS (SELECT 1 FROM pg_ts_dict d JOIN pg_namespace n ON n.oid = d.dictnamespace WHERE n.nspname = 'aps_search' AND d.dictname = 'spanish_folded_stop') THEN
		CREATE TEXT SEARCH DICTIONARY aps_search.spanish_folded_stop (TEMPLATE = pg_catalog.simple, STOPWORDS = 'spanish_folded', Accept = false);
	END IF;
END
$$;
-- @@
-- All six token types pg_catalog.spanish maps to spanish_stem. The three 001 did not re-map (asciiword, asciihword,
-- hword_asciipart) carry text without any accent, where unaccent passes the token through (NULL), so the folded list
-- applies to them too: "mas" written without the tilde is dropped like "más".
ALTER TEXT SEARCH CONFIGURATION aps_search.spanish_unaccent
	ALTER MAPPING FOR asciiword, word, asciihword, hword, hword_part, hword_asciipart
	WITH public.unaccent, aps_search.spanish_folded_stop, pg_catalog.spanish_stem;
-- @@
UPDATE schema_meta SET ts_config_ver = 2, schema_ver = 11 WHERE ts_config_ver < 2 OR schema_ver < 11;
-- @@
RESET search_path;
-- @@
RESET ROLE;
