# Contributing

Read `ARCHITECTURE.md` and `THREAT_MODEL.md` first.

## Ground rules
- Never run SQL or code received from another site, and never call `unserialize()` on transferred data. Check paths with `Security::safe_path()`, identifiers with `Security::is_identifier()`, and call `Security::can()` on every admin route.
- No new runtime dependency without an ADR in `ARCHITECTURE_DECISIONS.md`.
- No telemetry and no external requests (see `PRIVACY.md`).
- PHP 7.4 compatible, WordPress coding style (tabs, Yoda conditions, `snake_case`).
- Admin UI: build the DOM with `textContent`, never `innerHTML` with data.

## Pull requests
1. Branch from `develop` and open the PR against `develop`. Use Conventional Commits (`feat:`, `fix:`, `docs:`, `test:`).
2. Add tests: unit tests (`composer test`) for pure logic, scripts in `tests/e2e/` for migration behaviour.
3. Before pushing, run `composer test`, the relevant `tests/e2e/*.sh` and `gitleaks protect --staged`.
4. Update `README.md`, `TASKS.md` and `CHANGELOG.md` when behaviour changes, and only for features that exist.
5. Changes to Security, RemoteApi, Ops, Db, Files, Replacer or Connections need a second reviewer.

## Releases
`develop` is the working branch. Each push runs the tests and uploads both zips as an Actions artifact (`build.yml`). Nothing is published.

`main` is production. A push to `main` whose `Version` has no `v<version>` tag yet is released by `release.yml`:
1. It checks that `readme.txt` `Stable tag` and a `CHANGELOG.md` entry match the version, then runs the tests.
2. It commits the wordpress.org build (`bin/build-wporg.sh`, self-updater removed) to SVN trunk and `tags/<version>`, with the images from `.wordpress-org/`.
3. It creates the GitHub release `v<version>` with `sitecourier-<version>.zip`, which the self-updater installs.

To release: on `develop`, bump `sitecourier.php` Version, `readme.txt` Stable tag and `CHANGELOG.md`, push, check the build artifact, then merge into `main`. A push that keeps the version publishes nothing. The workflow needs the repository secrets `SVN_USERNAME` and `SVN_PASSWORD`.

To change only the wordpress.org images, merge the new files in `.wordpress-org/` into `main`, then run the "wordpress.org images" workflow (`assets.yml`) by hand. It uploads the images and publishes no version.
