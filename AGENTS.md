# AGENTS.md

Rules for coding agents and contributors on Carbure. Pending work: the GitHub issues.
The other repositories of `carbure-org` (Carbure-docs, Carbure-push, the mobile apps,
carbure_ynh, Carbure-scamprint) follow the same conventions in their own `AGENTS.md`:
change a shared rule (issues, branches, PRs, commits) in all of them.

## Project

Household budget/bank-transaction tracker: **portal** `portal/` (Vue 3 global build, no
bundler) + **PHP 8.2+ REST API** `src/` (no framework, no runtime dependency; Composer only
for dev tools: PHPStan, PHPUnit), also used by the **mobile apps** (iOS
`carbure-org/Carbure-app-ios`, Android `carbure-org/Carbure-app-android`). Transactions
synced via woob, categorized by keywords; push notifications
through the external relay Carbure Push (private repo `carbure-org/Carbure-push`: APNs, FCM);
read-only MCP server at `/api/mcp`. Production = Docker image (nginx + PHP-FPM + woob)
built by the GitHub release workflow; committing/pushing is not deploying.

## Specifications and documentation

The MkDocs site carbure.org, in the documentation repository
[carbure-org/Carbure-docs](https://github.com/carbure-org/Carbure-docs), is both the
documentation of the features and the **reference specification** of Carbure (features,
API, data model, security, mobile apps): read it before changing a behavior, and update it
in a pull request there, linked to the one of this repository (French `docs/page.md` and
English `docs/page.en.md`, checked by its CI; English headings keep the French anchors,
`## Title { #titre }`). The tests of the bank profiles and of the insight cookbook read its
pages (`CARBURE_DOCS_DIR`, or a checkout of Carbure-docs next to this repository; skipped
without it, always run in CI).

## Layout

| Path | Content |
|---|---|
| `src/api.php` | HTTP entry (`/api/*`); without `conf/<env>.ini` serves only `/api/setup` |
| `src/autoload.php` | Registers `ClassLoader` (PSR-4, on demand, no Composer), then `Config::load(getenv('APP_ENV') ?: 'prod')` |
| `src/lib/` | Namespace `Carbure\Lib`: `ClassLoader`, `Config`, `Db` (mysqli), `Logger`, `Jwt`, `Webservice` (+ security headers), `ApiError` (error with a stable code), `ApiResolver`, `ApiRoute`, `Woob`, `PushRelay` (client of Carbure Push), `Mailer` (SMTP), `Messages` (fr/en texts of the notifications), `Setup`/`Installer`, `Migrator`, `Setting`, `SqlTables` (tables read by an insight query), `Schema` (whether the table or the column of a migration is there, read once per request), `Network` (request from the local network), `RuleMatcher` (the categorization engine, used everywhere a rule meets a transaction) + `RuleConditions` (check of the conditions), `ScamPrint` (lab option: labels checked against the downloaded ScamPrint referential) + `Yaml` (reader of the YAML subset it uses: no YAML library), login steps: `SignedToken` (short-lived token of one purpose), `LoginCookie`, `Base64Url`, `Oidc` (single sign-on client) |
| `src/lib/import/` | Namespace `Carbure\Lib\Import`: statement import behind `BankFile::parse()`: `OfxReader`, `QifReader`, `CamtReader`, `CsvReader` (+ `CsvGeneric` fallback), `BankProfiles` (schema) |
| `src/lib/import/banks/` | One CSV profile per bank (`<id>.php` returns an array, no class: loaded by path by `BankProfiles`); fixtures `tests/fixtures/import/`, snapshots `…/expected/` |
| `src/resources/` | Namespace `Carbure\Resources`: `User`, `Bank`, `Transaction`, `Budget`, `Category`, `Rule` (rules with conditions; `/category/keyword` on top of them), `Insight`, `Device`, `Notification`, `ApiToken`, `Mcp`, `OAuth`, `System`, `Backup`, `Purge`, `Lab` (experimental options, off by default) |
| `portal/` | Mixins in `modules/`, API calls in `services/apiService.js`, texts in `i18n/<locale>.json` (loader `i18n.js`) |
| `swagger/` | OpenAPI via reflection + Swagger UI |
| `sql/carbure.sql`, `sql/migrations/` | Full schema; dated migrations (`Migrator`, table `schema_migrations`) |
| `tools/migrate.php` | CLI migrations (run by the Docker entrypoint) |
| `tools/woob-trust.php` | CLI run by the Docker entrypoint while woob trusts no keyring: trusts the official woob repository when its keyring is the pinned one (`WoobRepository::OFFICIAL_KEYRINGS`), then installs the modules |
| `tools/carbure-secret.php` | Executable run by woob itself to read a bank credential encrypted by Carbure (`Carbure\Lib\Secret`, key from `CARBURE_SECRET_KEY`, never from `data/`); loads `Secret.php` alone, no other class. Never written by path in the woob file: found at run time in `CARBURE_SECRET_TOOL` (set by `Woob::path()`), else `carbure-secret` on the `PATH` (Docker link) |
| `tools/install.php` | CLI installation without the web wizard (`Carbure\Lib\InstallCommand`, same path as `Setup`): scripted installs, YunoHost package |
| `docker/` | `Dockerfile`, `nginx.conf`, `docker-compose.yml`, `docker-compose.dev.yml`; `demo/` (`Dockerfile`, `entrypoint.sh`, `docker-compose.yml`, `run.sh`) = demo image (MariaDB + `seed.php --demo` inside) |
| `data/` | Untracked instance data: `conf/prod.ini`, `logs/`, `cache/`, `woob/` |
| `VERSION` | `dev` in the repository |
| `conf/*.sample.ini`, `testing.ini`, `e2e.ini` | Sample/test config (`prod.ini` never tracked) |
| `tests/unit/`, `tests/integration/` | PHPUnit (integration needs MariaDB) |
| `tests/portal/` | Portal unit tests (`node:test`) |
| `tests/e2e/` | Playwright, real API, DB recreated per test; `server/seed.php` = also `start.sh` data |

## Commands

```bash
./start.sh   # dev stack http://localhost:8000/portal/ (admin/admin-password); --reset --build --stop --clean
find src tests swagger -name '*.php' -not -path '*/node_modules/*' -print0 | xargs -0 -n1 php -l
composer install && composer phpstan   # dev tools (PHPStan, PHPUnit) + PHP types
for f in $(find portal -name '*.js' -not -path '*/vendor/*'); do cp "$f" /tmp/c.mjs && node --check /tmp/c.mjs; done
npm ci --prefix tools/eslint && npm run --prefix tools/eslint lint   # ESLint: portal + its tests (tools/eslint/eslint.config.mjs)
composer test                          # PHPUnit unit suite (vendor/bin/phpunit --testsuite unit)
DB_HOST=127.0.0.1 DB_USER=root DB_PASSWORD=root composer test:all   # + integration (recreates carbure_test)
node --test 'tests/portal/*.test.mjs'
cd tests/e2e && npm ci && npx playwright install chromium               # once
E2E_DB_HOST=127.0.0.1 E2E_DB_PASSWORD=root PHP_BIN=/path/to/php npx playwright test   # PHP_BIN defaults to php
git config core.hooksPath .githooks   # pre-commit lint, pre-push unit tests
```

## Local environment

- LF line endings (`.gitattributes`).
- Machine-specific notes (shell, how PHP/Composer are installed) go in an untracked
  `CLAUDE.local.md`, not here.

## API conventions

- Flow: `api.php` → `Webservice::exec()` → `ApiResolver::findRoute()` → static method in
  `src/resources/`. Route cache in APCu (fully qualified class names), auto-invalidated
  on file mtime changes (key versioned: bump it when the cached `ApiRoute` or class
  names change).
- **Namespaces**: `src/lib/X.php` = `Carbure\Lib\X`, `src/lib/import/X.php` =
  `Carbure\Lib\Import\X`, `src/resources/X.php` = `Carbure\Resources\X` (PSR-4: class name
  = file name, case-exact for Linux; a StudlyCase sub-namespace = a lowercase
  sub-directory). Classes are loaded on demand by `Carbure\Lib\ClassLoader`
  (`spl_autoload_register`, never Composer at runtime): no `require_once` between classes.
  Import every other class with `use` at the top, PHP's global ones included (`use Error;`,
  `use mysqli;`, `use Throwable;`); scripts outside `src/` (tests, `tools/`, `swagger/`)
  `use` the classes and load `src/autoload.php`.
- New resource: `src/resources/Foo.php` with `namespace Carbure\Resources;`, `final class Foo`
  and its routes: nothing to register (`ApiResolver` scans the directory). Swagger tags
  and logs use the short class name.
- Route = **public static** method with
  `#[ApiRoute('/path', method: 'GET', public: false, stream: false, raw: false, admin: false)]`.
  `public: true` = no JWT; `stream: true` = SSE (`Webservice::sendProgress()`/`sendHeartbeat()`);
  `admin: true` = administrators only, checked by `Webservice` before the method is called
  (403 of `User::requireAdmin()`; invalid with `public: true`); `quiet: true` = successful
  calls logged at DEBUG, errors unchanged (only `GET /health`, pinned by `ApiResolverTest`).
- **Read-only members** (`users.role = 'viewer'`): `Webservice` refuses them (403 `read_only`)
  on every route but GET. A route that only writes what belongs to the caller (own profile,
  second factor, devices, API tokens) declares `self: true`; `ApiResolverTest::SELF` pins
  that list and `RoleTest` walks every route as a read-only member. A GET that writes (the
  synchronization) calls `User::requireWriter()` itself.
- Request params (JSON body + query string) are injected **by name** into method params:
  renaming one breaks the API; unknown param → 400.
- **Errors**:
  - `throw new Error(msg, 4xx)` (code = HTTP status); `Exception` = 500.
  - Always give the 4xx code: an `Error` without code, any other PHP error (`TypeError`…)
    and a database error (`DbException`, `mysqli_sql_exception`) are internal
    (`Webservice::isInternal()`): 500 `Internal server error`, the message only in the log
    (found by the `uid`). PHP errors about the parameters of the route stay a 400.
    Response: `{"error","code","uid"}`.
  - An error a user meets in the portal is a
    `new ApiError(msg, 4xx, 'stable_code', ['name' => $value])` (`Carbure\Lib\ApiError`,
    still an `Error`): the response adds `error_code` (+ `params`), the English `error`
    unchanged.
  - Add `apiErrors.<stable_code>` (`{name}` placeholders) to the 6 `portal/i18n/*.json`
    (`tests/portal/apiErrors.test.mjs`).
  - The portal shows errors through `this.apiErrorText(error)` (its translation, else
    its message).
- SQL: prepared statements only (`Db::execute`, `Db::queryOne`).
- Current user: `Jwt::getUserIdFromToken()`; headers: `Webservice::getHeader()`.
- Admin actions (`users.role = 'admin'`; `is_admin` is no longer a column, only a
  deprecated field derived from the role in the responses and accepted by `POST|PUT /user`):
  use `admin: true` above; call `User::requireAdmin()` in the method only for a conditional
  check (e.g. `PUT /user` on another user or `role`). Portal shows them only if `isAdmin`. Non-admins read/edit
  only their own profile. `tests/unit/ApiResolverTest.php` pins the access level
  (public/user/admin) of every route: add each new route there.
- Passwords: `password_hash()`; legacy salted SHA-256 migrated at login (`User::verifyPassword`).
- `Logger` masks `password`/`token`; never log secrets otherwise.
- PHPDoc on every method; match existing style.
- **Types**:
  - Every parameter, return value and property has a native type (no
    `declare(strict_types=1)`: request params are coerced); arrays typed in the PHPDoc
    (`array<string, mixed>`, `list<…>`).
  - PHPStan checks it in pre-commit and CI: `phpstan.neon` (level 8 + rule
    `tools/phpstan/NativeTypesRule.php` + deprecation rules), tests `phpstan.tests.neon`
    (level 5). No `@phpstan-ignore`, no baseline.
  - Use the typed helpers: rows through `Db::select()`/`Db::result()` (never a `false`
    result), dates through `Month::timestamp()`, files through `File::read()`.
  - Route params come as strings from the query string: never a bare `bool` (`"false"`
    would be `true`); keep what the mobile apps send valid.
- **Complexity**: cyclomatic complexity ≤ 10 per function/method (rule
  `tools/phpstan/CyclomaticComplexityRule.php`, threshold in `phpstan.neon`): split a
  growing method into small private ones, use lookup tables instead of if/else chains.

## Domain rules

- **Household model**: all users see the same data; budgets/categories have no user
  column; a transaction belongs to the first owner (`MIN(user_id)`) of the synced account.
- **Transaction UUID** = `md5(rdate . label . amount)` (card labels truncated to 24
  chars), computed after `Transaction::cleanLabel()` + config `regex_label`. Identical
  rows in one batch: `md5(uuid . '#n')` (`Transaction::prepareAll()`). Changing label
  cleaning creates duplicates → needs a migration. The UUID has no account and is unique
  **per account** (`unique_uuid_account` on `uuid, account_number`): never look a transaction
  up by its UUID alone, use `Transaction::known()` / `sameAccount()` (two different
  followed account numbers = two transactions; anything else = the same one).
- **Statement import**: a bank's CSV format = a profile in `src/lib/import/banks/` with its
  anonymized fixture, its snapshot (`tests/fixtures/import/expected/`) and its row in the
  bank table of `docs/fonctionnalites.md` of Carbure-docs (tests check all three: open
  the Carbure-docs pull request first); no bank-specific rule in
  `CsvGeneric`. Existing snapshots must not change (labels feed the UUID).

## Compatibility & safety

- **Backward compatibility**: the mobile apps (iOS, Android) aren't updated with the
  server. Only add routes or optional params; never rename/remove or change an existing response format.
  `GET /health` publishes `min_mobile_version` (`Carbure\Lib\MobileApp::MIN_VERSION`): the
  oldest app still supported. Raise it only for an unavoidable break, once the new apps are
  on the App Store and Google Play.
- **Schema**: change via `sql/migrations/YYYY-MM-DD_name.sql` (mandatory
  `-- applied-if: …` line, test-checked) **and** `sql/carbure.sql`. Applied at container
  start, by setup wizard, or portal admin banner. Code must not depend on an unapplied
  migration; flag it as a deployment action.
- **Public routes** limited to: `POST /user/login`, `POST /user/login/mfa` (second step:
  needs the 5-minute challenge given by the password step), single sign-on
  (`GET /user/login/oidc`, `GET /user/login/oidc/callback`, `POST /user/login/oidc`; 404
  unless OIDC is configured), `GET /bank/sync` (JWT or `sync_token`), `GET|POST /mcp`
  (token or JWT), `GET /health`, MCP OAuth (`/.well-known/oauth-*`,
  `POST /oauth/register`, `GET /oauth/authorize`, `POST /oauth/token`). A unit test
  fails on any new public route.
- **Login without a password** (single sign-on): its steps are `SignedToken`s of their
  own purpose, its cookies go through `LoginCookie`, and it ends with
  `User::openSession()` (locked account refused); `System::loginMethods()` tells the
  portal which buttons to show.
- **Secrets**: nothing secret/personal/logs in the repo; samples use fake values. Never
  print or copy `data/conf/prod.ini`. Tests must not write to `data/logs/`.
- Security headers: API via PHP; portal via nginx (`docker/nginx.conf`, no `.htaccess`).
- **No external CDN**: every script, style, font and image is vendored and served locally
  (`portal/vendor`, `swagger/vendor`, docs: Material `privacy` plugin); the CSP of the
  portal and Swagger allows only `'self'` (+ `data:` images). `tests/portal/localAssets.test.mjs`
  checks it.

## Portal

- Every string via `t('key')`; add each key in **all 6** `portal/i18n/*.json`
  (fr, en, de, es, it, pt; same `{placeholders}`). Plurals: `<key>_one` / `<key>_other`,
  called with `t('key', { count })`, never "(s)". `tests/portal/i18n.test.mjs` checks
  parity, used and unused keys. The notifications and emails written by the server
  (`src/lib/Messages.php`) are there too, in the object `serverMessages`.
- Any added/changed feature gets a Playwright spec in `tests/e2e/specs/` (data: `seed.php`).
- Accessibility (WCAG 2.2 AA) is mandatory: text contrast ≥ 4.5:1 (icons 3:1) at rest,
  on hover and on focus — never lower it with `opacity` or a grey label on a colored
  background; a button class that sets its own background keeps it on hover.
  `specs/accessibility.spec.js` checks every tab: extend it when adding a screen or modal.
- A new library, font or image goes in `portal/vendor/` (listed in its `README.md` with
  version, source and license): see **No external CDN** above.

## Tests

- **Tests**: the CI of every carbure-org repository runs only the lint and the unit tests
  (and builds). End-to-end tests run only in
  [Carbure-release](https://github.com/carbure-org/Carbure-release), on the complete
  environment (`./run.sh`: every component together, before a release); a component keeps
  its end-to-end tests in its repository, but no CI job of its own runs them.

## README

Shared by every carbure-org repository:

- `README.md` in English, `README.fr.md` its French version, changed together; a language
  switch at the top of both.
- Header, in this order: icon, title, language switch, tagline, highlights line, call to
  action (demo or store buttons), badges, then the YouTube video of the project if it has
  one (server: the teaser; mobile apps: the mobile video).
- Badges, flat style, in this order: CI (one or more workflows) · version · platform ·
  stack · docs · license.
- Chapters, in this order: Features, the presentation chapters of the project, Getting
  started, its technical chapters, Development, Support, Contributing, License (in French:
  Fonctionnalités, Démarrer, Développement, Assistance, Contribuer, Licence).
- The Carbure README presents the server; each mobile app is presented in its own
  repository; the organization profile (`carbure-org/.github`) presents the whole project.

## Issues, branches, PRs and commits

- Every change starts from an issue (assigned, in the next milestone); the PR says `Closes #<n>`.
  No open milestone (the last one is released): create the next patch one (`v1.11.0` → `v1.11.1`).
- Never push to `main`: branch from `origin/main` as `<type>/<issue>-<short-topic>`
  (e.g. `fix/26-codeql-alerts`).
- PRs are squash-merged and the **PR title becomes the commit of `main`**: it follows
  [Conventional Commits](https://www.conventionalcommits.org/), checked by CI:
  `type(scope): description` — English, imperative, lowercase start, no final period.
  - types: `feat`, `fix`, `security`, `perf`, `refactor`, `docs`, `test`, `ci`, `chore`
    (`build`, `revert` also accepted);
  - optional scopes: `api`, `portal`, `sync`, `import`, `mcp`, `oauth`, `docker`, `db`, `deps`…;
  - breaking change: `type(scope)!: …` (exceptional: the mobile apps must keep working).
- Commit messages inside a branch: same format; body = bullet list of changes.
- A PR that takes up someone else's work (a contributor's PR, a patch from an issue) credits
  them: the squash commit ends with `Co-authored-by: Name <id+login@users.noreply.github.com>`
  (`gh pr merge <n> --squash --body "…"`, GitHub drops it otherwise), and the PR body says
  where the work comes from (`from #329`).
- Label the PR with its kind (`enhancement`, `bug`, `security`, `documentation`,
  `dependencies`): `.github/release.yml` groups the release notes by label.
- Every release adds its version to the changelog of the documentation, `docs/changelog.md`
  and `docs/changelog.en.md` of Carbure-docs (newest first: features, fixes, security, what
  to do when upgrading with the migrations), in a pull request of its own there.

## Definition of done

- PHP/JS lint clean (ESLint included), PHPStan clean; unit tests green, new code tested.
- Portal change: e2e spec added, e2e suite green (run locally, not by the CI: see [Tests](#tests)).
- PHP coverage ≥ 90 % in CI (unit + integration).
- SQL migration if schema changed, flagged as deployment action.
- Discovered debt or follow-up work: a GitHub issue opened; manual deployment steps written in
  the PR description (they go into the release notes).
- `README.md` (English) and `README.fr.md` (French) updated if behavior or API changes, and the page
  of the specification in Carbure-docs (French **and** English, see
  [Specifications and documentation](#specifications-and-documentation)).
