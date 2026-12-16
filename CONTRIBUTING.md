# Contributing

BMS is built by a small team for the Bend neighbourhood. `CLAUDE.md` is the rulebook: its rules apply to every change. Read it, and the design in `docs/superpowers/specs/2026-12-03-bms-rebuild-design.md`, before larger work. `README.md` says how to run BMS on your own machine.

## How a change gets in

- Work comes from GitHub issues on `BendOrg/bms`. An issue marked `needs-spec` waits for a specification; ask rather than guess.
- Branch from `develop` as `feature/<issue>-<short-name>`. Never push to `main` or straight to `develop`.
- Name the issue in every commit message (`#123`).
- Run the tests (`sail pest`) and the typecheck (`sail npm run typecheck`) before every commit. Do not commit with either failing.
- Open one pull request per phase into `develop` with the template in `.github/pull_request_template.md`. The other developer reviews it. A release is a pull request from `develop` into `main`.
- When a release needs a step by hand on the servers, add it to `docs/release-notes.md` in the same pull request. A change to how the servers are run goes into `docs/operations.md`. A ruling goes into `docs/decisions.md`.

## Migrations

Once a migration is released, it is frozen: production has run it and will never run it again, so a change to it would reach the tests but never the live database. `tests/Unit/Architecture/MigrationsTest.php` checks every migration listed in `tests/Support/released-migrations.sha256` against its SHA-256 and fails when one has changed, moved or gone.

- To change the schema, add a new migration (`sail artisan make:migration`, in the module's `database/migrations/`), even to fix a released one.
- Keep the timestamp `make:migration` gives it. Every module's migrations run in one list sorted by name, so the timestamp is the order: it must be later than every existing migration, and a foreign key to another module's table must come after the migration that creates that table. Use `Schema::` and `DB::table()`, never a model or a module class (CLAUDE.md rule 16).
- A migration that is not yet in the list may still be edited.
- When a migration is released, append its line to the list, in the pull request that releases it or the first one after:

  ```bash
  shasum -a 256 modules/<Name>/database/migrations/<file>.php >> tests/Support/released-migrations.sha256
  ```

  On Linux, `sha256sum` writes the same line. Never change or remove a line.
- CI's `upgrade` job builds a database with the previous release (the tip of `main`, or the pull request's base while `main` holds no release), seeds it with made-up data, then runs the pull request's `migrate` on it and checks that nothing is pending and the audit trail is intact. To try it in Sail on an empty database of your own: `git archive <previous ref> | tar -x -C <a folder Sail can see>`, then in `sail shell`: `DB_DATABASE=<empty db> bash scripts/test-upgrade.sh <that folder>`.

## Security

Report a security problem privately, as `SECURITY.md` says.

## Licence

BMS is not open source (`composer.json` says `proprietary`). There is no licence file.
