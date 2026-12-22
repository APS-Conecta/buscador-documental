# Changelog

All notable changes to `APS-Conecta/buscador-documental` are recorded here.

Format: [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/).
Versioning: [Semantic Versioning 2.0.0](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- "Buscar similares" on a result card lists up to 5 readable documents near the mean of the file's chunk vectors, with no embedding call; `GET /file/{id}/similar` answers 404 for a file the caller cannot read (#29).
- "Buscar similares" also in the opened document sidebar, with its own list per document (#217).

### Changed

- Each scanned page and standalone image is rasterised once in memory and read by one Tesseract call; text and confidence both come from its TSV, so images report real confidence and the ocrmypdf, Ghostscript and second Tesseract pass are gone (#26).

### Fixed

- `tools/restore.sh` refuses a keyed checksum or checksum that it cannot compute, or that is not 64 lowercase hex characters (one trailing newline allowed in the stored file), before it connects to the database (#131).
- A file whose lookup fails after another lookup of the same request completed is dropped like any unreadable hit, and the search keeps the hits already picked; `unavailable` stays for a request where no lookup has completed and every lookup of the call failed (#126).

## [0.1.3] - 2026-12-19

### Changed

- Documentation (#201): `buscador/02-performance.md` says deep paging reads the next positions of the stored id-only snapshot through an opaque position cursor, with no `OFFSET` query, instead of keyset pagination on a sort key and `file_id`.

## [0.1.2] - 2026-12-19

### Fixed

- A file skipped for good on the text lane keeps no extracted text at rest: `aps_search.fail_job` deletes the file's `page` and `chunk` rows when it writes `text_state = 'skipped'` — the vectors follow the chunks by `ON DELETE CASCADE` — in the same transaction, so text read before a password or server-side encryption was added leaves the index and every later backup; a retryable failure under five attempts and a vec-lane failure keep the rows, the schema-14 upgrade step deletes the rows files already skipped still hold, and search results stay unchanged because a skipped file was never in them (#85).
- Concurrent `occ buscador:scope:add` runs cannot leave two rules for one folder or for all team folders: the schema keeps at most one `scope_rule` per `(kind, file_id)` — a NULL `file_id` counting as equal — the upgrade step folds any duplicates an installation already holds (the lowest `id` of each wins), and `add` inserts in one statement, returning the existing rule's `id` without a second `scope.add` audit row or evaluation request, so «Excluir» on the administration page removes the folder from scope (#123).
- A pending purge that never ran does not outlive its user's pseudonym: the nightly housekeeping deletes every `aps_search.purge_pending` row whose token maps to no `pseudonym` row — a user deleted from Nextcloud whose erasure step never ran, or a row keyed by a bare uid from before the pseudonym tokens (#88) — in one set-based statement after the vanished-user sweep, reported as the `purges_forgotten` counter; a user who still exists keeps both rows, so a vetoed deletion still runs its purge, and file erasure stays with the reconciliation's reverse pass (#124).
- A parser answer the child cannot finish writing is `too_large` on the first attempt, not a retryable `ocr_failed`: `run_child` reads the child's result through the same size rule the supervisor's reader applies (one shared `RESULT_MAX` check in `jobbox`), so a text file whose JSON encoding grows past the child's `RLIMIT_FSIZE` — `json.dump`'s default `ensure_ascii` writes each non-ASCII character as a 6-byte `\uXXXX` escape — ends as «Demasiado grande» instead of being downloaded and parsed five times, and the parser daemon never loads an over-cap result into memory (issue #96) (#122).
- Word ordinals past `duodécimo` open their own article or section: masculine ordinal words up to `nonagésimo noveno` — the tens alone (`vigésimo`) and a ten with its unit glued or spaced (`decimotercero`, `décimo tercero`, `decimoctavo`, `vigesimoprimero`), with or without accents — open `Artículo …` labels and `TÍTULO`/`CAPÍTULO`/`PÁRRAFO`/`LIBRO` section lines as `primero` to `duodécimo` already do, the vocabulary being built once from a tens and a units list; in-sentence cross-references (`… entre el nonagésimo día anterior …`) stay body text because the closing-punctuation and heading-tail guards are unchanged, and `CHUNKER_VER` moves to `struct-4` (ADR-0012 point 4) so rows chunked with the wider vocabulary are distinguishable (#118).
- `tools/restore.sh` refuses a target that begins with `postgresql://` or `postgres://` as a connection string before the keyed checksum is read or any connection is attempted (#120).
- The administration page's "Comprobaciones" list words every detail the doctor reports as not ok in Spanish: each outcome now carries a machine code with its numbers as separate values (`code` and `values` beside `id`, `status` and `detail`, so `occ buscador:doctor` text output, `--json` and the exit code keep working for operators and monitoring), and the page maps the code to a Spanish phrase filled with those numbers — a paused reading points at the «Reanudar lectura» button the page already has, and a code with no phrase shows no detail at all, never the English sentence (#114).
- The administration page's "Comprobaciones" list labels every check the doctor emits: the `worker_role_limits` check (the limits on the `bd_worker` role) shows "Límites del servicio de lectura" instead of its raw id, and a lockstep test reads the check ids out of `Ops/Doctor.php` so a check cannot reach the page without a label (#115).
- Transitory articles chunk under their own heading: the labels `Artículo primero transitorio.-`, `Artículo 1º transitorio.-`, `ARTÍCULO PRIMERO TRANSITORIO.-` and a bare `Artículo transitorio.-` open their own article, and the closing punctuation stays required so the cross-reference `Artículo 1º transitorio de la Ley N° 20.000 dispone…` stays body text; the transitory section titles `Disposiciones transitorias` and `Artículos transitorios` remain headings in title or upper case (`ARTÍCULOS TRANSITORIOS` included), and lower-case wrapped cross-references stay body text (#117).
- A file in a team folder whose groupfolders grants table is missing loads like any other file: `FileFactsSource::load` reads the folder's grants and its advanced-ACL flag inside the one schema-drift fallback, so groupfolders removed with its tables while `oc_filecache` keeps the team-folder rows stores `x:recheck` principals and the live recheck decides (ADR-0003) instead of throwing — the outbox row settles within its attempts instead of parking, the file's `file_meta`, `file_state` and `file_acl` rows refresh, and the `permission refresh failed` warning stays out of the cron log (#112).
- A file that stopped being indexed is not a vector failure: the `vector_failures` check of `occ buscador:doctor`, the `failed` count of `occ buscador:status` and the `buscador_vector_failed` gauge count only files whose `text_state` is `indexed` — the predicate `aps_search.enqueue_vec_backfill` uses, written once as `VecBackfill::INDEXED` — and `occ buscador:profile refresh --retry-failed` resets and counts only those files, so an erased or permanently skipped file keeps `vec_state = 'failed'` and its failure records until it is read again, and a file indexed again has its vectors tried by every generation (#111).
- The nightly reconciliation repairs a file's stale folder chain: when a folder moves within one storage and its subtree expansion is lost or parked, the forward pass re-queues every eligible file whose stored `file_meta.ancestors` differs from the chain `FileFactsSource` walks in `oc_filecache` — a NULL chain included, a chain cut off at the walk's depth cap counts as current, and such re-queues count towards the per-day cap like other additions — so the folder filter ("Carpeta") stops returning the file under the old folder and starts returning it under the new one (#110).
- A row on its fifth, still-running attempt is not reported as parked: the parked count of `occ buscador:status` and the `outbox` check of `occ buscador:doctor` (and with them the `buscador_outbox_parked` gauge) count a row as parked only once its last attempt has ended without success — unsettled, attempts spent and without a live claim — through one predicate owned by `Outbox` (`Outbox::PARKED`, over `MAX_ATTEMPTS` and `STALE_CLAIM_MINUTES`, in place of a literal 5 that ignored `claimed_at`), so a row whose fifth attempt is running, or one whose attempt succeeds, is never counted (#109).
- A parked outbox row settles together with a later successful event of the same `(file, kind)`: `Outbox::done()` also settles the parked rows of the ids it is given (a row only means "re-evaluate this file", ADR-0013), so the pending and parked counts, the `outbox` check of `occ buscador:doctor` and the `buscador_outbox_parked` gauge clear instead of staying forever after a transient outage (#108).
- A search link whose `desde` or `hasta` date does not exist on the calendar (`2026-02-31`) falls back to the default for that field, so the search runs without the date bound instead of showing the date-format warning over an empty date field (#107).
- The Exacta OR relaxation searches the lexemes the text search configuration stores: a law, decree or RUT number typed with dots (`21.719`, `12.345.678-9`) joins the OR whole instead of being split into standalone numbers, the very-common-term drop and the choice of search plan read those same lexemes, and the relaxed query is built as a raw `tsquery` from them, so user punctuation never reaches it as operator syntax (#105).
- A relaxed Exacta search reads the word statistics once: when the OR relaxation runs (a `relax: true` search, or a thin strict pass), it reuses the answer the strict pass already read from `pg_stats` instead of asking the same question again, saving three round trips to the primary (#106).
- A search that fell back to keyword results shows the fallback notice on every cursor page, not only page 1 (#103).
- The search page's empty state carries the cap hint when a capped search returns no readable hits, instead of advising fewer words (#102).
- `ocr_ver` embeds a digest of the OCR policy's settings — the page-classification thresholds, the stopword list and the output-affecting OCR and confidence flags — so a change to any of them changes `ocr_ver` without a manual `POLICY` bump; the policy name stays readable, and the resource limits (the page timeout, `--jobs`) stay out (#101).
- Keyword search (Exacta, and Mixta through its keyword leg) searches only the words the query asks for: the OR relaxation, the glossary alternatives it ORs in and the choice of search plan read the query's positive words through one reader (`Glossary::positiveWords`), and an excluded glossary key keeps its expansion under the negation (#104).
- The `parser` container stays healthy while a long parse runs: the daemon refreshes the health file on every budget poll of the child it supervises (`parserd.py`, `jobbox.py`), not only between parses, so a parse of minutes keeps the container healthy and worker runs that wait on the parser can start while it parses (#99).
- The parser daemon's one-line failure note names the file and line where the exception was raised, not the frame that caught it (`parserd.py`); the parser and the worker format that place with one shared helper in `jobbox` (#98).
- A PDF whose page tree pypdf and pikepdf count differently keeps all of its pages: the text layer is read from pikepdf's normalized copy, and a file whose counts still differ is skipped as `corrupt`, not silently truncated (#100).
- Cleanup in the work volume removes a directory a parser child left at a job's result, sidecar or answer name, so the request is answered once with an error instead of rerunning on every pass until the supervisor gives up, and `purge` empties `in/` and `out/` (#97).
- The worker's submission empties the shared `in/` and `out/` work directories before it copies the input and after it reads the answer or gives up on the parser, so leftovers of abandoned jobs do not sit in the volume until the parser restarts (#95).
- The index stops indexing and requiring the 77 accented Spanish stop words (`más`, `también`, `había`, `tenía`, `será`, …) that survive the unaccent-then-stem chain: a folded stop-word dictionary runs between `unaccent` and `spanish_stem`, so a token is dropped with or without the tilde (#27).
- Extracted page text, headings, file names and query strings are normalized to Unicode NFC, so decomposed (NFD) text from macOS uploads matches (#27).
- A file whose recorded size is stale (External Storage, GroupFolders) indexes after two identical reads of the same bytes instead of being abandoned until it is skipped as `internal` (#30).
- macOS sidecar files (`._name`, `~$name`) never enter the job queue or the skipped list (#30).
- The worker stops claiming below 1 GiB free on its work volume, records the pause reason and the admin page shows it in Spanish until space returns (#30).
- The meaning search says it is not enabled when it lacks a profile or validation, not that the service is down (#20).
- Hybrid search keeps only vector hits within a cosine-distance ceiling (0.42) and a band (0.12) around the best hit, and runs the keyword leg alone for queries with a quoted phrase or a negated term (#28).
- The «Texto reconocido» tab flags an uncertain reading with the same `uncertain_below` threshold the search side resolves: a stored value that is not a whole number 1-99 falls back to 60 on both (#19).
- The search page, a result's details, the «Texto reconocido» tab, the search's messages and the admin page speak in «tú» (#152).
- A born-digital numeric table keeps its exact text layer instead of being re-OCR'd (#17).

### Changed

- The restore check of the disk-staged path asserts the restored chunk count equals the one the corpus step measured, not a literal 3 (#121).
- `Version000002Test` hands the migration one callable schema closure, built once in `migrate()` (#116).
- Documentation and CI (#113, #125, #151, #156, #158, #159): the `PrincipalResolver` docblock says `x:recheck` is also stored on files whose access is not modelled; the latency budget states the search bar as the top 5 of an Exacta page of 25 with a page-1 recheck up to `LISTED` readable files; the shared agent rules are rendered at APS-Conecta/.github@f55540f; the voice check is pinned to APS-Conecta/.github@5e646ea.

## [0.1.1] - 2026-12-08

### Fixed

- The page title «Buscador Documental» starts beside the navigation toggle (#142).
- Opening or closing a result's details leaves the page in place: nothing shifts sideways (#141).
- Date filters count Santiago calendar days (#73).
- A search reports its list as capped whenever the list is incomplete (#76).
- A search stores only files the live recheck allows before it counts them (#68).
- A glossary alternative stands only for the words it expands (#79).
- A statement timeout is recognised by its SQLSTATE, not by its English message text (#94).
- Team members find files in a team folder granted to a Team (#78).
- The exclusion tag `rag-excluded` is recognised in any letter case (#80).
- Deleting the `rag-excluded` tag lifts every exclusion instead of stalling (#91).
- A file under Nextcloud server-side encryption is skipped as `server_encrypted`, not as password-protected (#84).
- ocrmypdf gets the page timeout as its tesseract limit (#74).
- Each parser child gets a private TMPDIR, removed when the child ends (#71).
- The parser's child extends the parse budget by its OCR'd pages (#72).
- An answer over the supervisor's cap ends as `too_large`, not as `ocr_failed`, and is not retried (#83).
- Section headings with word numerals and suffixes are recognised (#86).
- A job given up for an old file version leaves the current version's state alone (#77).
- OCR frees each page's scratch files before the next page (#70).
- Permanent vector failures are recorded per generation (#82).
- `occ buscador:profile refresh` builds the vector index concurrently, and the backfill job builds none (#90).
- An outbox folder row is expanded only when its files can have changed (#81).
- Claimed outbox rows are handed back without violating `outbox_pending_uq` (#87).
- Every statement IndexDb runs stays on the primary when `dbreplica` is set (#75).
- The claim cap, `ClaimGuard::overCap()`, follows the per-lane Throttle settings (#15).
- The audit pseudonymizes users named `system` or `occ` and erases them on deletion (#88).
- Restore stages the decrypted dump in memory only when the memory is there (#89).

### Changed

- The worker parses a PDF with pikepdf once per run, reads a plain PDF from its path without an in-memory copy,
  and reads its header once (#16).
- A JS test guards the browser bundle against node crypto imports (#40).
- The e2e and canary output checks read each command's output to its end (#93).
- Documentation and CI (#132, #140, #145, #146, #148): the README is the Spanish technical landing; each release
  carries the app's screenshot `buscador-documental.png`, and each push to `main` replaces it on the newest published
  release; the release workflow pins the shared workflow that reads gestion-aio's `apps.pub`; the install job's
  indexing step waits for the adopted worker secret; the developer page draft counts 15 browser checks.

### Security

- Backup and restore pass no key material in process arguments, the keyed checksum's key included (#67).
- The worker's jobbox opens work-volume entries only as regular files (#69).
- The build dependency fast-uri is 3.1.9, which clears four Dependabot advisories against 3.1.8 (#39).
