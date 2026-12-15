<!-- aps-agent-rules: start f55540fc5da9596de29fe4dbb6eaa3faaa0cceb9; generated, edit in APS-Conecta/.github -->
<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# AGENTS.md: APS-Conecta/buscador-documental

These shared rules are written once in APS-Conecta/.github. The rules of this repo alone sit under "This repo", below the block.

- Language: code, identifiers, comments, tests, commits, PRs and issues are English. Text a person reads is Spanish (es-CL) in «tú». Domain terms keep the spelling `CONTEXT.md` gives them.
- Names: a shipped table, column, route, operation id or API field is never renamed; anything else is renamed only in code the change already touches.
- Change: the smallest change that fixes the root cause. DRY, KISS, YAGNI, SOLID.
- Gate: before a PR, run what CI runs (the "This repo" section lists the commands). A step not run is named in the PR, never reported as passed. Never weaken a gate; fix the input.
- Never hand-edit lockfiles, generated files, or dependency lists outside a ticket that names the dependency.
- One ticket per PR, holding every change its description claims; under 50 added lines of hand-written source (deleted lines don't count; generated output, upstream syncs and text-only rewrites excluded). A text-only rewrite changes only text a person reads (strings, prose and the tests that assert that text), never logic, names or structure.
- Commits and PR titles: English Conventional Commits; trailer `Assisted-by: <agent>:<model>`; author = the identity of `main`'s commits; no `Signed-off-by`; never force-push `main`.
- New files carry SPDX headers (`2026 APS Conecta`, `AGPL-3.0-or-later`).
- Secrets never appear on a command line or in a log.
- Security work starts with the repo's threat model when it has one.
- Cross-repo citations: `APS-Conecta/<repo>#N` and `<repo>#ADR-NNNN`.
- Agent skills: issues on GitHub (`APS-Conecta/buscador-documental`) through `gh`, see `docs/agents/issue-tracker.md`; canonical triage labels, see `docs/agents/triage-labels.md`; `CONTEXT.md` plus `docs/adr/`, see `docs/agents/domain.md`.
- `docs/agents/` and `.github/workflows/aps-agent-rules.yml` are rendered with this block from APS-Conecta/.github: edit them there.
<!-- aps-agent-rules: end -->

## This repo

- Gate: the jobs a pull request runs in `.github/workflows/ci.yml`, `.github/workflows/release.yml`, `.github/workflows/aps-agent-rules.yml` and `.github/workflows/aps-voice-check.yml`; a job that calls a reusable workflow (`uses:`) runs that workflow's steps at its pinned commit, with the inputs under `with:`.
- Local stacks run only in Docker, as `bd-` compose projects bound only to 127.0.0.1; stop or clean only the ones you started, and never kill a process by pattern.
- Generated: `app/lib/Search/glossary.json`, by `tools/build_glossary.py` from `buscador/data/aps-glosario-chile.md`.
- ADRs go in `buscador/adr/`, in English, in this form: `# ADR-NNNN — Title`, then Status, Affects, Context, Decision, Consequences.
- No interface with a single implementation.
- Every push or PR of this repo, and every PR to APS-Conecta/documentation for it, waits for the owner's approval: ask, with no default answer.
