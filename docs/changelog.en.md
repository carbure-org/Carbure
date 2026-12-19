---
title: "Changelog: the versions of Carbure"
description: "Every version of Carbure, from 1.0.0 to today: features, fixes and what to do when upgrading."
icon: material/history
---

# Changelog

The versions of Carbure, newest first. The details of each version (every pull request)
are in its [release notes on GitHub](https://github.com/carbure-org/Carbure/releases).

With Docker, upgrade with `docker compose pull && docker compose up -d` (see
[Updating](installation.md#mettre-a-jour)): the migrations of the database are applied when
the container starts, and the code works before them. On an existing web server, apply
them from the banner of the portal or with `php tools/migrate.php`. On YunoHost, the
upgrade of the package takes care of them (see
[YunoHost](yunohost.md#mettre-a-jour-carbure)). Back up the database before every upgrade.

## 1.14.0 — upcoming { #1140-a-paraitre }

**Features**

- **Balances of the accounts** on the home page: the balance given by the bank at the last
  sync of each synchronized account, with its date, and the total per currency.
- **Balance alerts**: everyone gets a notification (push or email, off by default) when the
  balance of a synchronized account goes below or above an amount, once per crossing. They
  are set in **My profile → Notifications**.
- **Rules with conditions**: a categorization rule combines several conditions (label,
  amount, direction), all of them or at least one; the rules apply in the chosen order
  (the first one that matches wins), can be disabled without being deleted and show the
  number of matching transactions before saving. The existing rules are kept as they are.
- **Read-only role**: a member of the household can see everything without changing
  anything; the portal hides the write actions and the API refuses them.
- **Sign out everywhere** from the profile, and for a user from the Users tab; changing a
  password signs the other devices out.
- **Encryption of the bank credentials** kept by woob, with a key given outside the data
  folder (see *When upgrading*), and **editing the credentials** of a connected bank,
  keeping its accounts and transactions.
- **Administration → Devices**: every device of the instance, and their removal.
- The **Checked transaction** box sits at the top of the window of a transaction, next to the amount.
- The banner of a new release stands out more and closes with one click.
- **Administration → Lab**: experimental options, off by default. The first one flags the
  transactions whose label is listed in [ScamPrint](https://github.com/carbure-org/Carbure-ScamPrint),
  an open referential of bank labels reported as fraudulent: a **Reported** badge in the
  list, advice and where to report the fraud in the detail, and a notification to the
  household; the tab shows a preview of it on a made-up transaction. It is a signal, not a
  verdict; nothing about the instance is sent.
- A new sub-category takes the color of its parent category.
- **Rules by category**: the Rules tab sorts the rules by category, like the Categories
  tab; the **By priority** view keeps the order of application and changes it.
- **Search by amount**: an amount typed in the search (`42,50`, `-42.5`) finds the
  transactions of this amount; a whole amount (`42`) the ones from 42.00 to 42.99.
- The **Administration** menu no longer has an **API** tab: the API documentation
  (Swagger UI) stays at the `/swagger/` address of the server.
- **Administration → Logs**: the message of each entry is folded until its line is
  clicked.
- **ScamPrint**: the referential is checked once a week and downloaded only when it
  changed.
- Below a failed synchronization, the bank modules update button is gone: it stays in the
  header of the Accounts tab.

**Fixes**

- **Synchronization**: the same transaction on two followed accounts of the household is
  no longer dropped as a duplicate; renumbering an account moves its transactions; a bank
  whose credentials cannot be decrypted no longer stops the others from syncing; woob's
  backends file is replaced at once, so an interrupted write cannot lose it.
- **Import of a statement**: the preview uses the chosen account.
- **Validation in the bank app** (Crédit Mutuel notably): a validation waited for in vain is
  handled as a strong authentication. The household is told that it is needed, the portal
  offers to approve it, and the sync does not start another 10-minute wait.
- **Categories**: a category that has sub-categories is no longer offered to categorize a
  transaction by hand; when a sub-category is added, the portal points out the rules that
  still target the parent category.
- **Budget**: an expense category refunded more than spent in the month shows the amount
  received, in green, instead of 0.
- **Local network over HTTP**: the login no longer loops when `public_url` is in HTTPS.
- **AI agent (MCP)**: the refusal of the token in the URL points to OAuth.

**Security**

- The session of the portal is kept in an `HttpOnly` cookie instead of the browser
  storage; reads with this cookie from another site are refused.
- The sessions are revoked on a password change, on the removal of a user and by *Sign
  out everywhere*.
- **AI agent (MCP)**: the token in the URL (`?token=`) is refused by default, and a portal
  session is never accepted there.
- The last administrator can no longer be removed or demoted.
- Changing your password or your email asks for the **current password**, and a password
  has 8 characters at least.
- Internal errors (database, PHP error) answer `500 Internal server error` with their
  `uid`: the detail stays in the logs.
- The Docker image ships the Alpine fixes released since 1.13.0
  (OpenSSL, BusyBox, libxml2, Expat, nginx).

**When upgrading**

- **Encrypt the bank credentials (recommended)**. Doing nothing, everything works as
  before: the credentials stay in plaintext in `data/woob` and the **Accounts** page tells
  the administrators. To encrypt them:
    1. generate a key: `openssl rand -base64 32`;
    2. **keep a copy outside the server and its backups** (password manager): without it,
       the credentials of every bank have to be typed again;
    3. give it to the container, **never in `data/`**:
        - Docker Compose: add `CARBURE_SECRET_KEY=<key>` to `docker/.env` and uncomment
          the `CARBURE_SECRET_KEY` line of `docker/docker-compose.yml`;
        - Synology: container stopped → **Edit** → **Environment** → variable
          `CARBURE_SECRET_KEY` (see [Secure the installation](synology.md#securiser-linstallation));
        - or a Docker secret named `carbure_secret_key`;
    4. restart Carbure: the credentials already saved are encrypted at the next call to
       woob.

    Details, replacing the key and error cases:
    [Encryption of the bank credentials](securite.md#chiffrement-des-identifiants-bancaires).
- **AI agent configured with `?token=` in the URL** (ChatGPT in particular): it no longer
  connects. Move it to OAuth or to the `Authorization` header, or turn **Allow the token
  in the URL** back on in the **AI agent** tab; revoke and create again the tokens already
  pasted in a URL (see [Token in the URL](mcp.md#jeton-dans-lurl)).
- **Signing in again**: everyone signs in to the portal once more (the session moves to a
  cookie). After changing the password from the mobile app, the app goes back to its
  login screen.
- **API scripts and clients**: the `is_admin` field of the users is deprecated, `role`
  decides. `is_admin` is still returned (derived from the role) and accepted by `POST|PUT /user`.
- Seven migrations: `2026-11-25_transaction_account`, `2026-11-27_user_tokens_valid_after`,
  `2026-11-28_user_role`, `2026-11-29_category_rule`, `2026-12-18_user_drop_is_admin`,
  `2026-12-18_bank_account_balance` and `2026-12-18_balance_alert`.

## 1.13.0 — November 23, 2026 { #1130-23-novembre-2026 }

**Features**

- Free **comment** on a transaction and **note** on a budget.
- **Insights**: the cards are reordered by drag and drop; a negative insight shows its
  minus sign.
- **Trends**: custom charts and comparison of categories.
- **Categories**: a category can be marked **without budget** (it moves to the *Not
  budgeted and off-budget* section, without overspending); a sub-category is added from
  the row of its parent; the category picker shows first the categories of the direction
  of the transaction (expense or income).
- **Change the category** of the selected transactions, or of a transaction from the
  Budget tab, which also lists the uncategorized transactions.
- **Import of a statement**: the account of the imported transactions is chosen in the
  preview.
- The bar of the recurring transactions folds, like the selection bar.
- **Purge** of the household data from **Administration → Purge**, from the local network
  only (see [Purge](portail.md#purge-menu-administration)).
- **AI agent (MCP)**: analysis tools by month, recurring series, duplicates and one-off
  transactions.
- **Docker**: at the first start, the official keyring of the woob repository is trusted
  automatically when it matches the fingerprint known to Carbure; another keyring still
  has to be trusted by hand in the Accounts tab.

**Fixes**

- A refund larger than the spending is no longer counted as an overspending.
- The budget of a parent category shows the transactions put directly on it.
- **Synchronization**: the `woob_relabel` setting (off by default, see
  [`[woob]`](configuration.md#woob)) replaces a transaction whose woob module fixed the
  label, instead of saving it a second time.
- The demonstration data is reloaded every day and ends with the current month.
- **Accessibility**: the accessible name of the controls includes their visible text.

**Security**: the Docker image is rebuilt on PHP 8.5.13 for the Alpine fixes.

**When upgrading**

- Three migrations: `2026-11-06_budget_note`, `2026-11-07_insight_position` and
  `2026-11-19_transaction_comment`.

## 1.12.0 — November 1, 2026 { #1120-1er-novembre-2026 }

**Features**

- **Split** a transaction across several categories.
- **Manual accounts** and **transactions entered by hand**, on a manual or synchronized
  account; the synchronized and the manual accounts each have their block, and the **+**
  of the synchronized accounts replaces *Connect a bank*.
- **Tags** to follow the cost of a project: list and summary of a tag, a tag chosen by
  typing it with autocompletion (see [Tags](portail.md#tags)).
- **Advanced search** of the transactions by amount, kind, categories, accounts and
  period; the active filters are shown below the search bar.
- **Transactions**: lighter view with a search bar and a strip of the recurring ones;
  delete and select all the transactions shown; the **counted date** of a transaction
  can be changed so that it counts in the previous or the next month.
- **Insights**: the main ones are enabled by default, the others are added with the **+**
  button; an **alert** warns when an insight crosses a threshold (alerts included in the
  backups).
- **Rules**: a category chosen by hand is never overwritten; optional amount on a rule.
- **Budget**: copying the previous budget is offered only when the month has none.
- **AI agent (MCP)**: propose an insight from a need in natural language.
- **Docker**: `SYNC_INTERVAL` is declared in the image.

**Fixes**

- Transactions tab fitted to a phone: compact figures and a single scroll.
- The payments of the bank stay counted in the insights once a transaction is split; a
  split allocates the whole amount of the transaction.
- The sub-budgets are fetched again at each load of the budgets.
- The health checks of the API are logged at debug level.

**When upgrading**

- Seven migrations: `2026-10-30_transaction_split`, `2026-10-31_tags`,
  `2026-11-01_insight_enabled`, `2026-11-02_category_source`, `2026-11-03_insight_alert`,
  `2026-11-04_insight_largest_expense` and `2026-11-05_rule_amount`.

## 1.11.0 — October 27, 2026 { #1110-27-octobre-2026 }

**Features**

- **Portal on a phone**: the everyday tabs move to a bar at the bottom of the screen, the
  others, the profile, the theme and the logout to its **More** menu; the header fits on
  one line.
- **Calendar** of the recurring transactions of the month in the Transactions tab.
- **Rules**: the **Keep the existing categories** setting (off by default) limits the rules
  to uncategorized transactions.
- **Data up to date without reloading**: every API response carries the versions of the
  data (`X-Carbure-Changes` header); the portal reloads the open tab when another member
  of the household or a synchronization changed what it shows.
- **Translated error messages**: the portal shows the errors of the API in the language of
  the user. The API adds a stable code (`error_code`, `params`) to its errors, without
  changing the existing fields (see [API](api.md#code-stable-dune-erreur)).
- **Devices**: a mobile app logged in without a notification token appears in **My
  profile → My devices**; its token is registered as soon as it gets one.
- **Published port**: `CARBURE_PORT` (in `docker/.env`) chooses the port of
  `docker/docker-compose.yml`, `8080` by default.
- The [YunoHost package](yunohost.md) is available.

**Fixes**

- **Banks**: banks asking for a validation from the first connection (Crédit Mutuel…)
  connect from the portal; the modules that needed missing Python packages (Banque
  Populaire, Caisse d'Épargne, Société Générale…) load; the choice of the Banque Populaire
  region is accepted. At the first bank, a warning reminds that the synchronization
  depends on the connectors of woob.
- Messages are shown above the dialogs; a switch refused by the API goes back to its
  position.

**Security**: nginx accepts 30 login attempts per minute and per client
(`/api/user/login`, `/api/user/login/mfa`, `/api/oauth/token`), then answers `429`.

**When upgrading**

- Two migrations: `2026-10-28_device_without_token` and `2026-10-29_data_change`.
- **Behind a reverse proxy**, the client address is read from `X-Forwarded-For` when the
  proxy has a private address (default): if your proxy has another address, set
  `TRUSTED_PROXIES`, otherwise the whole household shares the same login limit. After the
  upgrade, check that the logs show the addresses of the clients. See
  [Login rate limiting](securite.md#limitation-des-connexions).

## 1.10.0 — October 23, 2026 { #1100-23-octobre-2026 }

**Features**

- **Budget alerts** with a **global threshold** (every budget), which can be turned off,
  and **per-category thresholds** (**My profile → Notifications**).
- **End-of-month salary**: an incoming transfer dated **the 25th or later** counts for the
  next month (from the 26th before). The day is set with `next_month_day`
  (**Administration → Settings**, `0` never to move a transfer).
- **New version**: a banner tells the administrators when a version of Carbure is
  published. The server asks the public GitHub API for the latest version once a day,
  sending nothing about the instance; `update_check=false` turns it off.
- **Scripted installation**: `tools/install.php` installs Carbure without the web wizard
  (see [Run the wizard](installation.md#3-lancer-lassistant)); it is used by the
  [YunoHost package](yunohost.md).
- The mobile apps are published: App Store and Google Play links in **My profile → My
  devices**.

**When upgrading**

- Migration `2026-10-27_budget_alert_threshold`: the alert settings are kept; a user who
  watched a single budget keeps this budget, at its threshold, without a global threshold.
- The new salary day only applies to the transactions imported or synchronized after the
  upgrade.
- **First installation with Docker Compose**: `docker compose pull && docker compose up -d`
  uses the published image (without `pull`, Compose built the image from the clone).

## 1.9.1 — October 21, 2026 { #191-21-octobre-2026 }

**Security**: the image requires PHP 8.5.12, which fixes the PHP2Shell flaw. Upgrade
without waiting; no migration.

## 1.9.0 — October 20, 2026 { #190-20-octobre-2026 }

**Features**

- **Currency**: new optional `currency` setting (ISO 4217 code, `EUR` by default) in
  **Administration → Settings**, to show the amounts in another currency (no conversion).

**Fixes**

- **Synchronization**: each account starts with the list of the accounts of its bank
  (`woob bank list`) before its transactions; some modules (Crédit Mutuel) did not find
  the account without it. An account the bank no longer lists ends in error, with a clear
  message, instead of "Account not found".

**When upgrading**: no migration.

## 1.8.0 — October 18, 2026 { #180-18-octobre-2026 }

**Features**

- **Administration → Mobile push**: the registration of the instance with Carbure Push,
  its key and the status of the service.
- **My devices** also lists the web browsers logged in to the portal.
- A **QR code** in **My devices** opens the mobile apps on this server.

**Fixes**: an optional woob setting left empty is no longer written.

**When upgrading**

- Migration `2026-10-26_user_browser` (without it, no browser is listed).
- The `push_url` setting is removed: the notification service is always Carbure Push
  (`https://api.carbure.org`), a value left in `/data/conf/prod.ini` is ignored.
- The QR code gives the address of the API to the mobile apps: set `public_url`
  (**Administration → Settings**) if the portal is also opened through a local address.

## 1.7.0 — October 18, 2026 { #170-18-octobre-2026 }

**Features**: the [demo image](installation.md#essayer-carbure-demo) creates a `demo` /
`carbure` account and a random administrator password, and runs read-only, without
privileges (`docker/demo`).

**Security**

- The insight queries only read the budget tables, with a bounded run time.
- The bank credentials no longer go through the woob command line.

**When upgrading**: no migration.

## 1.6.0 — October 17, 2026 { #160-17-octobre-2026 }

**Features**

- **Demo image** with MariaDB and sample data.
- **Two-factor authentication** in its own profile tab, with the list of the trusted
  browsers.
- **Carbure Push**: `https://api.carbure.org` by default, and a consent asked before the
  registration.
- The categories move to **Administration**.
- The **API** tab tells when a reverse proxy blocks Swagger UI.

**Security**: personal data is no longer written to the server logs.

**When upgrading**: migration `2026-10-25_device_model` (model, system and app version of
each mobile device, unknown until its next connection). It also fixes the platform of the
Android devices already registered, recorded as iOS until then: their push notifications
work again.

## 1.5.0 — October 17, 2026 { #150-17-octobre-2026 }

**Features**

- **Two-factor authentication** (TOTP), which an administrator can require.
- **Backup and restore** of the household data in **Administration → Backup** (a ZIP; the
  import **replaces** the data of each imported type).
- **Languages**: Spanish, Italian, German and Portuguese.
- **Push notifications** through the Carbure Push service, for iOS and Android.
- Profile in tabs, with the choice of the budget watched by the alerts.
- API documentation (Swagger UI) in **Administration → API**.
- A "safety cushion" starter insight and the [insight recipes](insights.md).

**When upgrading**, **in this order**:

1. **Back up the database**.
2. **Push notifications**: 1.5.0 no longer sends the notifications to Apple (APNs) itself
   but goes through Carbure Push. Until the instance is registered there, **no push
   notification is sent** (everything else works normally). In 1.5.0, the default address
   of the service (`https://push.carbure.org`) is wrong: set `push_url` =
   `https://api.carbure.org` (the default from 1.6.0, setting removed in 1.8.0). Register
   the instance right after the upgrade (see
   [Push notifications](installation.md#notifications-push-carbure-push)), then remove the
   `[apns]` section and the `.p8` key from `/data/conf`.
3. **Update** the image. Three migrations: `2026-10-23_device_platform` (`ios` for the
   existing devices), `2026-10-23_user_budget_alert_category` (every budget watched for
   the existing users) and `2026-10-24_user_mfa` (empty tables).
4. **Check** that **Administration → API** shows Swagger UI (otherwise, the reverse proxy
   adds an `X-Frame-Options: DENY` header to remove for `/swagger/`), and that the
   large-expense threshold is in **My profile → Notifications**.

Before requiring two-factor authentication (`mfa_required`), set it up on your own account
and keep your recovery codes; if they are lost: `mfa_required=false` in
`/data/conf/prod.ini`. On an instance that is not in French, set the savings category of
the **Trends** (`savings_category`). The sample configuration no longer has the cleaning
rule `regex_label["/\s(CARTE.*|CARTE|CART|CAR|CA|C)$/"]=""`: keep it in your `prod.ini`
if it is there (removing it would create duplicates of card transactions).

## 1.4.0 — October 16, 2026 { #140-16-octobre-2026 }

**Features**

- **Statement import** for the main French banks and neobanks, one CSV profile per bank.
- **Email notifications**, the channel chosen by each user, and **budget alerts** when the
  spending reaches a threshold.
- Light or dark **theme**, system display preferences (high contrast, forced colors); the
  portal can be installed as an app.
- **Bank modules** updated from the **Accounts** page, the woob repository trusted by an
  administrator.
- Search of the transactions with a similar label, deletion of a transaction, followed
  accounts shown under their bank.

**Security**: no external resource (CDN) in the portal; the sync token in the URL is
deprecated (`X-Sync-Token` header).

**When upgrading**: five migrations (`2026-10-18_transaction_deleted`,
`2026-10-19_user_theme`, `2026-10-20_user_notification`,
`2026-10-21_user_budget_threshold`, `2026-10-22_budget_alert`). A scheduled task passing
the token in the URL (`?token=…`) still works: pass it in the `X-Sync-Token` header.

## 1.3.0 — October 13, 2026 { #130-13-octobre-2026 }

**Features**: `woob config update` at each start of the container; a readable name for
each connected bank; removal of a bank from the **Accounts** page; the history kept when a
synchronization fails, and a scheduled synchronization retried after a validation on the
phone.

**When upgrading**: migration `2026-10-17_bank_backend_label`.

## 1.2.0 — October 13, 2026 { #120-13-octobre-2026 }

**Features**: several logins of the same bank; names for the followed accounts; accounts
added in two steps, from those woob lists; synchronization of every account; copy of the
budgets of the previous month; woob debug logs in the synchronization log.

**Security**: the signature of the woob modules is checked (`gpgv`).

**When upgrading**: migration `2026-10-16_bank_account_label`.

## 1.1.0 — October 11, 2026 { #110-11-octobre-2026 }

**Features**: validation of the strong authentication of a bank from the portal;
statement import offered on an empty month; security policy.

**When upgrading**: `docker-compose.yml` can move MariaDB to a new major version (see
[Updating](installation.md#mettre-a-jour)).

## 1.0.5 — October 9, 2026 { #105-9-octobre-2026 }

**Features**

- **Recurring transactions**: a "Monthly" badge on the transactions of every month
  (salary, rent, subscriptions, bills), and the list of those not arrived yet this month.
- **Identical transactions kept**: two genuine identical transactions on the same day are
  no longer merged.
- **Simpler login**: the portal finds the API by itself.

**When upgrading**: `docker-compose.yml` moves to **MariaDB 13** (from 11). Back up the
database first; to stay on MariaDB 11, keep `image: mariadb:11`.

## 1.0.4 — October 6, 2026 { #104-6-octobre-2026 }

**Features**

- **Quick start**: the installation wizard offers about 30 categories, 100 rules and 13
  starter insights.
- The **bank of origin** in the detail of a transaction.
- The month and the year in the header, limited to the months that have transactions.
- **Logs** in JSON Lines, with the IP address of the client, and their retention
  (`log_retention_days`).

**When upgrading**: migration `2026-10-15_transaction_bank`. The existing logs are kept
forever until `log_retention_days` is set; a tool reading `data/logs/carbure_*.log` must
read the new format.

## 1.0.3 — October 5, 2026 { #103-5-octobre-2026 }

**Features**: **statement import** OFX/QFX, QIF, CSV and CAMT.053 with a preview of the
duplicates; a richer budget flow; **Settings** and **Sync** tabs in the administration;
search in the category picker.

**When upgrading**: no migration. Without Docker, allow 2 MB requests
(`client_max_body_size 2m;`) for the import.

## 1.0.2 — October 4, 2026 { #102-4-octobre-2026 }

**Features**: Claude connects to the MCP server with OAuth 2.1, without a token; budgets
per sub-category; **Administration** menu; `./start.sh` development stack.

**When upgrading**: migration `2026-10-14_oauth`. Behind your own nginx, route
`/.well-known/oauth-*` to `src/api.php` as `docker/nginx.conf` does.

## 1.0.1 — October 3, 2026 { #101-3-octobre-2026 }

Much lighter Docker image on Alpine; transaction icons in the colors of their category;
woob fixed on a NAS ("config file … is readable by group or other users").

## 1.0.0 — October 3, 2026 { #100-3-octobre-2026 }

First public version: transactions, budget and flow of the month, insights and trends,
categorization rules, bank synchronization by woob from the portal, MCP server for the AI
agents, administrator and user profiles, `amd64`/`arm64` Docker image with automatic
migrations.
