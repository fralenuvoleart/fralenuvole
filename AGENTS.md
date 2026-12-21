# Working rules for `fralenuvole`

WordPress administrator plugin (`github.com/fralenuvoleart/fralenuvole`) managing multi-environment
configuration, URL rewriting, caching, translation adapters, and the RUM beacon across the site
portfolio.

Global rules live in `~/code/knowledge/USER.md` (loaded automatically); do not duplicate them here.

## Project knowledge

- Read `~/code/knowledge/projects/fralenuvole/activeContext.md` at the start of a task, and
  `systemPatterns.md` before structural changes.
- Update `activeContext.md` (≤ 60 lines) and `progress.md` after significant changes.
- Save task plans in `plans/` at the repository root.

## Plugin invariants & verification

- Production code: follow the option-naming (`debugger_*`, never `debug_*`), `dirname( __DIR__, N )`,
  and `FRL_RUM_COLUMNS` contracts documented in `~/code/knowledge/FACTS.md` and `systemPatterns.md`.
- Invariant tests must end with `frl_test_done();`; check coding standards with
  `vendor/bin/phpcs -q; echo $?`.
- Group invariant tests by subsystem in `tests/invariants/<subsystem>-test.php` (keeping incompatible
  `define()` or WordPress function stubs in separate subsystem files); extend existing subsystem files
  on bug fixes rather than creating date-, audit-, ticket-, or single-bug-named test files, and never
  leave un-gated test scripts outside `check.sh`.
- Keep comments short (1–2 lines stating what or why); longer rationale belongs in `systemPatterns.md`.
- If a fix regresses something, revert and report.
