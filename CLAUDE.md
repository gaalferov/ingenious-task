# CLAUDE.md

Guidance for Claude Code in this repository. The project rules shared with other agents live in `AGENTS.md`:

@AGENTS.md

## Claude Code tooling in this repo

- Agents (read-only reviewers): `generalist-reviewer` (what breaks in ordinary and failure flows), `spatie-guidelines-reviewer` (conventions no tool enforces), `ddd-reviewer` (domain model and module boundaries, pragmatic DDD).
- Skills: `ddd-modeling` (designing a module's model before code), `phpstan-burndown` (fixing static-analysis errors without hiding them).
- Hooks: a strict-types / inline-FQCN reminder after PHP edits, and a Pint check on changed PHP files when a turn ends. Both are read-only and skip silently when `jq` or the containers are missing.
