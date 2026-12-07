# Decision record (to be completed by the owners; keep the signed copy outside the repository)

**Buscador Documental**

| Decision | Choice | Decided by | Date | Reference (document id, minute, ticket) |
|---|---|---|---|---|
| Legal basis and lawfulness (Ley 21.719, Ley 20.584) | _ | counsel | _ | _ |
| DPIA approved, owner | _ | data protection owner | _ | _ |
| Staff notice text approved | _ | counsel and the establishment | _ | _ |
| Retention: index, audit log, backups | _ | counsel | _ | _ |
| `all_readable` mode: allowed? conditions | _ (default: not allowed) | establishment | _ | _ |
| Remote meaning-search endpoint allowed? conditions | _ (default: not allowed) | establishment | _ | _ |
| Included folders for the pilot | _ | establishment | _ | _ |

**«IA»** (APS-Conecta/gestion-aio#164)

| Decision | Choice | Decided by | Date | Reference (document id, minute, ticket) |
|---|---|---|---|---|
| Legal basis and lawfulness of reading documents with health data (Ley 21.719, Ley 20.584) | _ | counsel | _ | _ |
| Folders and apps with patient data: read by «IA» or kept out | _ (owner's choice: read) | counsel and the establishment | _ | _ |
| No read or view log | _ (owner's choice: none) | counsel | _ | _ |
| Editions published without prior approval | _ (owner's choice: no approval) | counsel and the establishment | _ | _ |
| Retention: reports, Editions, Readings, backups | _ (proposed: 90 days, 12 months, while the document version exists, backups per the establishment's policy) | counsel | _ | _ |
| Reading each Reader's calendars for the Personal list, without storing them | _ | counsel | _ | _ |
| A tag that keeps a file or folder out of «IA» | _ (proposed: none) | counsel and the establishment | _ | _ |
| Connector pointed away from the suite server? conditions | _ (default: suite server only) | establishment | _ | _ |
| DPIA part for «IA» approved, owner | _ | data protection owner | _ | _ |
| «IA» staff notice approved | _ | counsel and the establishment | _ | _ |

**«Escriba Virtual»** (APS-Conecta/ia#68, the section of «IA» that records Meetings; same review, APS-Conecta/gestion-aio#164)

| Decision | Choice | Decided by | Date | Reference (document id, minute, ticket) |
|---|---|---|---|---|
| Legal basis and lawfulness of recording Meetings and turning them into text to write their Actas (Ley 21.719, Ley 20.584) | _ | counsel | _ | _ |
| Recordings and Transcripts: purpose | _ (design's choice: only to write and rewrite the Meeting's Acta, which its Secretario de actas checks by hearing the Pieces and reading the Transcript) | counsel | _ | _ |
| Recordings and Transcripts: who can reach them | _ (design's choice: through «IA», the Secretario de actas alone; «Estado», for an admin or a member of a group the «IA» admin page is delegated to, shows a cut-off Meeting's Secretario de actas, title and times and can end it or delete its Recording; the files belong to the Recordings account, disabled for login) | counsel and the establishment | _ | _ |
| Recordings and Transcripts: retention | _ (design's choice: deleted by «Finalizar», or by the daily retention job's first run a day or more after the Acta is saved; an Interrumpida Meeting has its Acta written after 7 days; a Meeting whose Acta failed keeps them until «Reintentar» saves it) | counsel | _ | _ |
| Recordings and Transcripts: outside backups | _ (design's choice: the nightly backup skips the Recordings account's home; a disk lost before the Acta is written loses that Meeting; Transcript text and the Model's notes are in the database, which the nightly backup copies, while a Piece or an Acta is processed, and an Acta's Run that fails after its last attempt keeps them until «Reintentar») | counsel and the establishment | _ | _ |
| Actas: folder permissions | _ (design's choice: saved in the «Actas» folder of the Secretario's Destination; whoever can open it reads and corrects the Acta; «IA» adds no permission) | establishment | _ | _ |
| Actas: clinical content, a clinical case meeting included | _ (design's choice: recorded like any Meeting; nothing detects or removes patient data) | counsel and the establishment | _ | _ |
| The consent step | _ (design's choice: the Secretario de actas confirms «Informé a los asistentes que la reunión será grabada.» before recording starts; the others present are not asked) | counsel | _ | _ |
| The local Speech model | _ (design's choice: in its own container in the suite, reached only through Nextcloud's AI layer) | establishment | _ | _ |
| No-logs rule | _ (design's choice: no audio, Transcript or Acta text in any log) | establishment | _ | _ |
| DPIA part for «Escriba Virtual» approved, owner | _ | data protection owner | _ | _ |
| «Escriba Virtual» staff notice approved | _ | counsel and the establishment | _ | _ |
