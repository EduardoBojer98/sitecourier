# Contributing

Thanks for helping! Please read `ARCHITECTURE.md` and `THREAT_MODEL.md` first.

## Ground rules
- Security-first: never execute SQL or code received from another site, never call `unserialize()` on transferred data, validate every path with `Security::safe_path()`, every identifier with `Security::is_identifier()`, and check `Security::can()` on every admin route.
- No new runtime dependencies without an ADR in `ARCHITECTURE_DECISIONS.md`.
- No telemetry or external requests (see `PRIVACY.md`).
- Keep PHP 7.4 compatible; WordPress coding style (tabs, Yoda conditions, `snake_case`).
- Admin UI: build DOM with `textContent`; never `innerHTML` with data.

## Pull requests
1. Branch from `main`; Conventional Commits (`feat:`, `fix:`, `docs:`, `test:`).
2. Add or update tests: unit (`composer test`) for pure logic, e2e scripts in `tests/e2e/` for migration behaviour.
3. Run `composer test`, the relevant `tests/e2e/*.sh`, and `gitleaks protect --staged` before pushing.
4. Update docs (`README.md`, `TASKS.md`, `CHANGELOG.md`) when behaviour changes. Never document a feature before it exists.
5. Security-sensitive changes (Security, RemoteApi, Ops, Db, Files, Replacer, Connections) need a second reviewer.
