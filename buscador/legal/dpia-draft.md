# DPIA draft (for the data protection owner to complete)

Owner: _to be named_. Status: draft built from the design and the tests; risks and acceptance are for the owner to assess.

Sections 1–4 cover Buscador Documental, sections 5–8 cover «IA», sections 9–12 cover «Escriba Virtual», the section of «IA» that records Meetings, and section 13 records the decision for each.

## 1. Processing
Purpose: let staff find documents they can already open, faster. Data subjects: staff, and any person named in the included documents. Categories: free text of documents (possibly incidental personal data; health data should not be present by policy but cannot be excluded), file names, owner names, access lists. Recipients: none beyond people with existing access; optional remote meaning-search endpoint (off by default). Location: the establishment's server. Retention: until the file is deleted, excluded or the account removed; audit log 90 days (proposed); backups per the establishment's policy.

## 2. Necessity and proportionality
Opt-in folders only; no new access is created (results are rechecked live); `rag-excluded` and the pause give control; erasure follows deletion. Open point for the owner: whether the benefit justifies indexing folders that may hold clinical content.

## 3. Risks and controls (with the proof in the repository)
| Risk | Control | Proof |
|---|---|---|
| A person finds a document they may not read | stored access lists as a prefilter, live recheck as the authority; failures close | `RecheckTest`, `e2e/rbac.sh` (adversarial matrix), `SearcherTest` |
| A revoked share keeps showing | live recheck; permission changes queued; doctor alerts after 1 h | `e2e/events.sh`, `DoctorTest` |
| A download-disabled share leaks content through a snippet | title only; text view refused | `HitBuilder`, `UiServicesTest`, `e2e/ui.sh` |
| Excluded or deleted content stays in the index | exclusion deletes; erasure on deletion; reconciliation | `e2e/erasure.sh`, `e2e/reconcile.sh`, `e2e/scope.sh` |
| Document text in logs | log hygiene with sentinels in every sink | `e2e/logs.sh` |
| Hostile documents harm the server | parser container without network or secrets, size and ratio caps | `sandbox_selftest.py`, `e2e/egress.sh`, `e2e/formats.sh` |
| Text leaves the server | worker on an internal network; only the administrator's endpoint is an exception | `e2e/egress.sh`, `OutboundCallsTest` |
| Stolen backup | AES-256 with a key kept apart; keyed checksum; restore checks | `e2e/restore.sh` |
| A compromised worker or database role | limited role, bounded writes, security review | `buscador/stride-worker-channel.md` |
| Restored backups resurrect erased text | documented replay of erasures | restore runbook |

## 4. Residual risks to assess
Incidental health data in included folders; the optional remote endpoint; shared accounts; a compromised administrator (can read the index through the application's own tables); backups stored without encryption at rest on the establishment's side.

## 5. «IA»: processing
«IA» is built (APS-Conecta/ia at d9b20e3, `lib/Bulletin/Editions.php`); this part was drawn from its spec (APS-Conecta/gestion-aio#162), and its proofs name the tickets that built each control.

Purpose: review documents for errors, gaps and unclear wording, and write recurring Bulletins that summarise chosen Sources for groups of staff, with the suite's local Model. Data subjects: staff, and any person named in the documents read, patients included. Categories:
- the text of files that the person «IA» works for can open, health data included. Unlike Buscador, «IA» does not keep patient-data folders out (owner's decision, «IA» ADR 0001);
- text derived from it and stored: Review reports (findings that quote the document); Readings (for each version of a Bulletin's documents, a short summary, its expiry date and the Cargos it concerns); Editions (the Resumen, which is the AI-written summary; the list of file versions read; the Sources that could not be read);
- calendar events: of a Bulletin's calendar Sources, read as one of its Editors; and of the Reader's own calendars, which, with the Cargos in Readings, build the Personal list and «Para ti» when the Reader opens them, without a Model call, and are never stored;
- staff data: who asked for a Review, who a Run acts as, Editor, Reader and Cargo groups, who corrected an Edition;
- the Model's input and output, which pass through Nextcloud's TaskProcessing tables until «IA» stores the result.

Recipients: a manual report, only its requester; an automatic report, anyone who can open the file; an Edition, its Editor group and only the Readers who can open every file it read; the «Documentos» table, only Editors, for files they can open. No one outside the establishment. Location: the establishment's server. The Model runs in the suite's Ollama container and is reached only through TaskProcessing and the standard connector (gestion-aio ADR 0003). The one exception is the quality test: about 20 real protocols are copied to the owner's own machine and read there by the same Model (APS-Conecta/ia#17). Retention: reports 90 days; Editions 12 months; a Reading until its document changes or is deleted; TaskProcessing tasks deleted as soon as the result is stored, plus a sweep for leftovers; backups per the suite's backup and the establishment's policy. No read or view log: reports and Editions name the file versions they used, but nothing records who viewed a report or an Edition («IA» ADR 0001).

## 6. «IA»: necessity and proportionality
No new access: every read and every view is checked live against Nextcloud's permissions, and every Run acts as a real person. The Model is local. The Personal list is built without a Model call. Unattended work runs only in Off hours. Open points for the owner: whether reading files that hold patient data is proportionate to the benefit, and whether publishing AI-written Editions without prior approval («IA» ADR 0002, guarded by the quality bar) is acceptable.

## 7. «IA»: risks and controls
| Risk | Control | Proof (ticket) |
|---|---|---|
| A person sees, through «IA», content of a file they can't open | live check on every report, Reading, Edition, Personal list and «Documentos» view; a Reader sees an Edition only while they can open every file it read; a manual report is its requester's only | APS-Conecta/ia#2, #10, #12, #15 |
| A revoked share keeps a summary visible | checks run when a page is read, not only when it was written | APS-Conecta/ia#2, #10, #12, #15 |
| A Run reads as the wrong person | an automatic Review acts as whoever added or changed the file, else an active Editor who can open it, else it fails and notifies nobody; a Bulletin acts as an Editor who can open every Source, and Sources must be open to the whole Editor group | APS-Conecta/ia#7, #9, #11 |
| The Model's mistakes reach Readers | marked «Escrito por IA»; an expiry date kept only if it is in the text, Cargos only from the establishment's list; a finding whose quote isn't in the text is dropped; Editors correct or withdraw; below the quality bar (90 %) in the owner's test, «IA» ships with the Resumen and expiry dates hidden | APS-Conecta/ia#2, #10, #14, #17 |
| A half-written Edition shows after a crash | an Edition is published only when complete; work resumes from its last step | APS-Conecta/ia#6, #10 |
| Document text leaves the server | the Model runs in the suite; «IA» reaches it only through TaskProcessing and the standard connector | APS-Conecta/ia#2, APS-Conecta/gestion-aio#167 |
| Copies of document text pile up | each TaskProcessing task deleted once its result is stored; report and Edition retention; Readings replaced and deleted with their document | APS-Conecta/ia#2, #10, #16 |
| Document text in logs | no document text or Model output in any log, checked with a sentinel document | APS-Conecta/ia#2 |

## 8. «IA»: residual risks to assess
Health data appears in reports, Readings and Editions by design; nothing can tell who looked at what through «IA»; an administrator can point the standard connector at another server, which would send text out; the quality test copies about 20 real protocols to the owner's own machine; the small Model publishes mistakes until an Editor corrects them; a compromised administrator can read «IA»'s tables; backups carry «IA»'s tables.

## 9. «Escriba Virtual»: processing
«Escriba Virtual» is the section of «IA» where a Secretario de actas records a Meeting and gets its Acta («IA» ADR 0003). It is built: this part is drawn from APS-Conecta/ia at d9b20e3 and APS-Conecta/gestion-aio at 4c30d69, and each proof in section 11 is a test or a file at those commits.

Purpose: write the Acta of a Meeting held in one room, from its Recording. Data subjects: the people present, and anyone named in what is said, patients included. Categories:
- the Recording: the Meeting's audio, captured by one device's browser, paused parts left out, up to 3 hours of recording time, cut into Pieces of at most 30 seconds (`Meetings::MAX_RECORDING`, `Meetings::MAX_DURATION`);
- the Transcript: the text the Speech model takes from each Piece, without saying who spoke;
- the header the Secretario de actas types: title, place, who presides, Asistentes, «Se excusan» and Tabla, copied into the Acta as typed; of these, only a typed Tabla's items reach the Model;
- the Acta: an ODT the Model writes from the Transcript, saved as the Secretario de actas in the «Actas» folder of the Destination they chose, with the Asistentes and the Secretario's name in it;
- staff data: who the Secretario de actas is, their Destinations, and each Meeting's title, state and times;
- the Speech model's text and the Model's input and output, which pass through Nextcloud's TaskProcessing tables until «IA» stores the result; while an Acta is written, its Run also stores the Model's notes of the round in the database.

Recipients: the Recording and the Transcript, through «IA», only the Meeting's Secretario de actas. An admin or a member of a group the «IA» admin page is delegated to sees, in «Estado», each Interrumpida Meeting's Secretario de actas, title and times, without its content, and can end it (its Acta is written) or delete its Recording. The Acta, whoever can open its Destination: «IA» adds no permission («IA» ADR 0004). «Escriba Virtual» is on for all staff until an admin or a member of a group the «IA» admin page is delegated to limits it to groups or turns it off, so any member of staff can be a Secretario de actas. No one outside the establishment.

Location: the establishment's server. The Recording and the Transcript are files in the home of the Recordings account, `ia-grabaciones`, which «IA» creates disabled for login and with no quota; they are kept there, not in the database («IA» ADR 0005). A Piece the server has not taken yet waits in the recording browser's storage on that device. The Speech model (Parakeet TDT 0.6B v3) runs in its own container in the suite (gestion-aio ADR 0004), the Acta's Model is «IA»'s, and «IA» reaches both only through Nextcloud's AI layer (gestion-aio ADR 0005).

Retention: the Recording and the Transcript stay while the Meeting records. An Interrumpida Meeting left alone ends by itself 7 days after its cut, and its Acta is written. Once the Acta is saved, they are deleted by the Secretario's «Finalizar» or by the daily retention job's first run a day or more after the Acta was last saved (`Meetings::KEEP`, `RetentionJob::INTERVAL`), so they stay at least a day unless the Secretario finalizes the Acta first; each «Rehacer acta» saves a new Acta and starts that day again. A Meeting whose first Acta could not be saved keeps them until «Reintentar», by an admin or a member of a group the «IA» admin page is delegated to, saves it. What is deleted in the Recordings account's home skips its trash bin, and the suite's nightly backup skips that home (gestion-aio#177). Actas are ordinary files: «IA» never deletes them, and their versions, trash bin and backups follow the establishment's policy.

## 10. «Escriba Virtual»: necessity and proportionality
The Recording exists only to write the Acta and is deleted soon after it; through «IA», only its Secretario de actas hears it or reads its Transcript; it stays out of the database and the backups; the Speech model and the Model run in the suite. Recording does not start until the Secretario de actas confirms that they told the people present. Whoever can open the Destination corrects the Acta in its file. Open points for the owner: whether recording a whole Meeting is proportionate to writing its Acta; whether the Secretario's confirmation is enough without each person's consent; and whether Meetings where patients are discussed, a clinical case meeting among them, may be recorded.

## 11. «Escriba Virtual»: risks and controls
| Risk | Control | Proof (test at APS-Conecta/ia@d9b20e3 unless named) |
|---|---|---|
| A person other than its Secretario de actas hears a Recording or reads a Transcript | every route that plays a Piece or shows a Transcript answers its Secretario de actas alone; anyone else gets "not found", and `MeetingMapper::ofSecretary` makes no exception for an admin | `tests/seam/MeetingPiecesTest.php` `testAnyoneButItsSecretarioGetsNotFound`; `tests/seam/ReadyActaTest.php` `testEachPieceOfTheMeetingPlaysForItsSecretarioAlone` |
| An admin or a member of the delegated group learns what was said through «Estado» | «Estado» lists an Interrumpida Meeting's Secretario de actas, title and times, never its audio or text | `MeetingPiecesTest.php` `testEstadoHoldsNothingOfTheMeeting`; `tests/seam/ForgottenMeetingTest.php` `testEstadoListsEachInterrumpidaMeetingWithoutItsContentAndAnAdminEndsOrDeletesIt`; `tests/seam/EstadoTest.php` `testOnlyAdminsAndTheDelegatedGroupSeeEstadoAndItsMenuEntry` |
| Recordings land in a person's Files, quota or tasks | the Recordings account, disabled for login and with no quota, holds them; each Piece's task carries that account, not the Secretario de actas | `MeetingPiecesTest.php` `testTheRecordingsAccountIsDisabledForLoginAndHoldsTheAudioAndTheText`, `testThePieceTaskIsNeitherTheSecretariosNorKeptOnceTheTextIsStored`, `testTheRecordingsAccountOutlivesARepair` |
| A Meeting is recorded without the people present being told | it does not start until its Secretario de actas confirms «Informé a los asistentes que la reunión será grabada.» | `MeetingPiecesTest.php` `testAStartIsRefusedWithoutConsentATitleOrAFolderTheSecretarioCanOpenOrWithATypedFieldOverItsLimit`; `tests/browser/escriba-spoken.spec.js` "what «Escriba Virtual» cannot do is said plainly, and no Meeting starts" |
| Recordings and Transcripts outlive their Acta | «Finalizar» deletes them; the retention job finalizes every Meeting whose Acta has been ready a day; an Interrumpida Meeting nobody acts on ends after 7 days and the same rule follows; what is deleted skips the trash bin | `ReadyActaTest.php` `testFinalizarDeletesTheRecordingAndTranscriptAndLeavesTheActas`, `testTheRetentionJobFinalizesEveryMeetingReadyForADayAndNoOtherOne`; `ForgottenMeetingTest.php` `testAnInterrumpidaMeetingNobodyActsOnFor7DaysEndsByItselfAndItsActaIsWrittenThenKeptADay` |
| Recordings and Transcripts reach the backups | they are files in the Recordings account's home, not in the database once stored; the nightly backup skips that home and keeps a home whose name only begins like it | `MeetingPiecesTest.php` `testTheDatabaseHoldsNeitherTheAudioNorTheText`; gestion-aio@4c30d69 `aps/acceptance/checks/95-reboot.py` (the archive holds nothing of `ia-grabaciones`' home), `aps/images/borgbackup/Dockerfile` (its build fails without the exclude) |
| Audio or text leaves the server | the Speech model runs in its own container in the suite and needs no network; «IA» reaches it only through Nextcloud's AI layer | gestion-aio@4c30d69 `aps/images/speech/test_speech.py` (every check runs the image with no network); gestion-aio ADR 0004 |
| Audio, Transcript or Acta text in logs | none in Nextcloud's logs, checked with a sentinel in the audio and with the Transcript's and the Acta's own text; the Speech model writes no request line | `MeetingPiecesTest.php` `testNoLogHoldsTheAudioOrTheText`; `tests/seam/ActaTest.php` `testTheModelsTasksAreGoneAndNeitherALogNorATableHoldsTheActa`; gestion-aio@4c30d69 `aps/images/speech/speech.py` (`log_message`; no test reads the container's log) |
| Copies of the Transcript pile up in task tables | each Piece's task, and each task of an Acta's Run, is deleted once its result is stored | `MeetingPiecesTest.php` `testThePieceTaskIsNeitherTheSecretariosNorKeptOnceTheTextIsStored`; `ActaTest.php` `testTheModelsTasksAreGoneAndNeitherALogNorATableHoldsTheActa` |
| An Acta reaches people who should not read it | saved as its Secretario de actas in the «Actas» folder of a Destination they can open and create files in, never in the «Recursos Humanos» folder; «IA» adds no permission | `ActaTest.php` `testTheActaIsSavedInItsDestinationsActasFolderNamedByItsTitleAndLocalDate`; `tests/seam/DestinationsTest.php` `testAFolderTheyCannotOpenOrCreateFilesInIsRefusedAndNothingIsAdded`; `tests/seam/RecursosHumanosTest.php` `testItsMembersCannotChooseItOrAnythingInItAndAreToldWhy` |
| The Model's mistakes stand in an Acta | the Acta ends «Borrador redactado con IA a partir de la grabación; revisado por …» and is corrected in its file; the typed place, who presides, Asistentes and «Se excusan» never reach the Model | `ActaTest.php` `testTheActaHasTheClassicLayout`, `testTheTypedHeaderNeverReachesTheModel` |

## 12. «Escriba Virtual»: residual risks to assess
Whatever is said is recorded: a Meeting where patients are discussed, a clinical case meeting among them, puts health data in its Recording, Transcript and Acta, and nothing detects or removes it. The consent step is the Secretario's own confirmation: «IA» shows nothing to the others in the room, records no one's consent and lets no one object. Before its Acta exists, a Recording can stay for days: up to 7 for an Interrumpida Meeting, and with no limit for a Meeting whose first Acta failed, until «Reintentar» saves it (`ActaRun::keep` leaves such a Meeting unready, and the retention job takes only ready ones); each «Rehacer acta» starts the day before deletion again. While a Piece's text waits in its task, and while an Acta is written, Transcript text is in the database (the tasks' input and output, the Run's notes), which the nightly backup copies; an Acta's Run that fails after its last attempt keeps the Model's notes so far until «Reintentar» (`Run::retry` keeps a Run's results, `Run::fail` clears them). An admin can enable the Recordings account, and whoever runs the server can read its home on disk. An administrator can point the Speech model's address or the standard connector at another server, which would send audio or text out. A Piece the server has not taken yet stays in the recording browser's storage on that device. Actas are ordinary files, kept by versions, the trash bin and backups. No test reads the Speech model's or Ollama's container logs.

## 13. Decision
Buscador Documental: approved / approved with conditions / not approved: _owner, date, reference_.

«IA»: approved / approved with conditions / not approved: _owner, date, reference_.

«Escriba Virtual»: approved / approved with conditions / not approved: _owner, date, reference_.
