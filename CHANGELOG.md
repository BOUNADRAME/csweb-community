# Changelog

All notable changes to **CSWeb Community Platform** are documented here.

This project follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/).

Major versions are aligned with the upstream **CSWeb** distribution
maintained by the U.S. Census Bureau ([csprousers.org](https://csprousers.org)).
Minor and patch versions follow the Community fork's own pace.

## Branching strategy

- `master` — next major in development (currently future v9)
- `8.x` — v8 maintenance branch, security and bugfix backports

See [CONTRIBUTING.md](CONTRIBUTING.md) for the full workflow.

---

## [Unreleased]

### Fixed

- **update.sh**: `./update.sh edge` also works in a clone of a single tag (`git clone -b v8.0.x --depth 1`): the branch is fetched first.
- **update.sh**: stops before changing anything when Docker is not running, and rolls back when the build fails (the code stayed on the new version without CSWeb being rebuilt).

### Removed

- Copy of the documentation sources (`docs-nextra/`) and its deployment workflow: it was not used here and had become outdated. The documentation lives on the `master` branch and at https://bounadrame.github.io/csweb-community/ ; a clone of a version is lighter and holds only CSWeb.

---

## [8.0.23] - 2026-12-17 (branch `8.0.x`)

### Fixed

- **Sync Activity**: agents directories stayed empty ("0 agents"), projects were not linked and agent details were not read when a dictionary carried its value sets in an older form (`Call to a member function getValuePairs() on array`). Such value sets are now skipped, and a directory that cannot be read no longer stops the others.

---

## [8.0.22] - 2026-12-17 (branch `8.0.x`)

### Fixed

- **Sync Activity**: after an update, the agent variables are detected again with the new rules (a detection saved by an older version was kept, so for example `C_UTILISATEUR` "Code utilisateur" of a connection dictionary stayed undetected); "Back to automatic detection" also detects again. A variable of a repeated record with no recent value is no longer dropped.

---

## [8.0.21] - 2026-12-17 (branch `8.0.x`)

### Added

- **Releases and updates.** `update.sh <version>` is the standard update of a
  Docker server, as with the tags: fetches the tags, checks out the release,
  completes `.env` automatically with the variables the version adds (existing
  values untouched), rebuilds and recreates only the csweb container, and puts
  the previous version (code and `.env`) back when CSWeb does not answer within
  3 minutes. Servers that chose the published image download it instead. First
  time: `git fetch origin && git show origin/<line>.x:update.sh | bash -s <version>`. Every push to the branch publishes a `X.Y-edge` image for a
  test server. A Release workflow (Actions › Release) turns the Unreleased
  part of this changelog into the next version, with tag, GitHub Release notes
  and images.
- **Sync Activity: projects and agents directories.** A login dictionary (one
  case per agent: PRAPS2_UTILISATEURS, EPI_User Login…) is used as the agents
  directory of its project. For each data dictionary, CSWeb finds the variable
  holding the agent code from the values (the variable whose recent values are
  codes of a directory), whatever its name or its place in the case id; the
  same match tells which project the dictionary belongs to, so several projects
  on one server stay apart (name prefix and shared tablets break ties). Agents
  then show their name, phone, profile, unit and assigned tablet from the
  directory, across a shared CSWeb account; a tablet that only downloads is
  matched by its account or its tablet name. Directory agents who never sent
  anything are listed as never synced. New "Project" filter; Settings ›
  Projects shows each link with its match rate and lets an administrator
  change it.

### Fixed

- Sync Activity settings: variables of a record allowed to repeat (for example
  the user record of a registry dictionary) are listed; their first occurrence
  is read. Before, only the case id variables of such a dictionary appeared.
- Agent detection: a dictionary whose name or label is about agents or users
  (for example PRAPS2_UTILISATEURS, "agents et superviseurs") gives its code and
  name variables as the agent's; access codes, tablet, profile, country, site,
  training, active flag and last sync variables are never taken.

---

## [8.0.20] - 2026-12-16 (branch `8.0.x`)

### Fixed

- **Sync Activity showed almost no agent on servers where tablets connect with
  a shared or administrator account.** Every account that synchronized is now
  listed, whatever its role; the tracked roles only decide which accounts
  without any sync are listed as "never synced".
- **Agents are the people declared in the questionnaire.** When cases declare
  the agent (code or name), the Agents tab shows one row per agent, even when
  every tablet uses the same CSWeb account (for example one "cspro" account);
  the account is shown under the name, marked "account shared by N agents".
  Without a declaration, the row stays the CSWeb account.
- Agent variable detection: login dictionaries (`USER_LOGIN`, `USER_NAME`,
  `USER_PHONE`, `USER_NAME_CE`…) are recognised; passwords, counts
  (`NBRE_ENQ`), types, dates, places, e-mail and other people (trainer,
  household head, respondent) are never taken for the agent.
- Settings panel: "Could not read this dictionary" now shows the reason;
  labels or values saved in another encoding no longer break the answer.

---

## [8.0.19] - 2026-12-16 (branch `8.0.x`)

### Added

- **Sync Activity page** (menu Reports › Sync Activity): who synced, from which
  device and when, read from the CSWeb synchronization history — no breakout
  needed, so it works from the first synchronization, cPanel included.
  - **Colour status** per agent and per device: green = up to date (last sync
    under 24 h by default), orange = late, red = silent (3 days by default),
    grey = account that never synced. Counters on top, clickable as filters.
  - **Agents**, **Devices** and **Journal** tabs; search, filters (dictionary,
    period, status, role, direction), sorting on every column, paging done on
    the server, auto-refresh every minute.
  - **Export CSV** (Excel, with the current filters) and **Print / PDF** (print
    layout with the filters and counters).
  - **Agent contact**: name and phone of the CSWeb account, plus the agent
    code, name, phone and supervisor read from the **questionnaire**: CSWeb
    finds these variables in each dictionary on its own, whatever their names
    (names and labels in French, English, Portuguese, Spanish; value sets;
    recent values), and reads them from the last case sent by each device. An
    account used by several agents and a device shared by several accounts are
    flagged.
  - **Settings in the page** (Settings permission), stored in the database, no
    environment variable: late / silent thresholds in minutes, hours or days,
    tracked roles (administrators are not tracked by default), the
    dictionary variables to use, a readable name per device.
- Breakout Health: an **Agents** strip (up to date / late / silent / never
  synced) linking to Sync Activity.

### Changed

- Sync Report: when no dictionary has breakout data, the page explains that the
  report needs a breakout (MySQL / MariaDB) and links to Settings › Data and to
  Sync Activity, instead of a red "add a configuration" message and an empty
  menu entry.
- Indexes added to `cspro_sync_history` (account, device and time), built online
  by the scheduler, or by the page on small tables. They also speed up the "last
  sync of this device" lookup CSWeb does at every synchronization.

---

## [8.0.18] - 2026-12-10 (branch `8.0.x`)

### Fixed

- **Sync Report often showed "undefined" instead of the report.** Three causes:
  - Inside Docker, CSWeb called its own API through the public address with the
    port removed (`https://example.org:8443/api/` became `https://example.org/api/`),
    an address often answered by something else or not at all. It now calls the
    container's own Apache, `http://127.0.0.1/api/` (8.0.x; 8.1.x already had
    `CSWEB_INTERNAL_API_URL`). `CSWEB_INTERNAL_API_URL` overrides it on both lines.
  - The list of dictionaries connected to every breakout database on each page
    load, with no timeout: one slow or unreachable database made the request time
    out. It now reads the counters precomputed by `csweb:breakout-metrics`, as
    Breakout Health does, and counts live only a dictionary without stored
    counters, with a 3-second connection timeout.
  - A failed request showed `undefined`: the page now shows the reason (API
    unreachable, timeout, HTTP status) with a **Retry** button.
- Data Settings: a missing source table, or a breakout database that does not
  answer, no longer breaks the whole list; connections time out after 5 seconds;
  a dictionary no longer reuses the connection of the previous one.
- Sync Report: dictionaries are sorted by label (the sort compared a missing key),
  and dictionaries whose breakout database is not MySQL / MariaDB get a clear
  message (the report needs MySQL) instead of an error on the table.
- Internal API calls: connection timeout of 10 seconds; a network error returns a
  readable JSON error instead of a body the pages could not decode.

### Added

- **Docker image published on GitHub Container Registry** for every release tag:
  `ghcr.io/bounadrame/csweb-community:8.0.18` (fixed, for production),
  `:8.0` (newest release of the line) and `:latest` (newest release of the
  newest line). `docker-compose.ghcr.yml` runs it instead of building on the
  server; `CSWEB_IMAGE_TAG` in `.env` picks the version. Git tags never move.

---

## [8.0.17] - 2026-12-10 (branch `8.0.x`)

### Fixed

- **Breakout configuration failed on a PostgreSQL database shared with another
  application** ("Unknown database type _numeric requested,
  Doctrine\DBAL\Platforms\PostgreSQL120Platform may not support it"). To find
  the tables of a dictionary to (re)create, the breakout read every column of
  every table in the target database, and stopped on any column type Doctrine
  does not map (PostgreSQL arrays such as `numeric[]`, PostGIS, enums) used by
  the other application. It now reads table names only. Still only the tables
  of that dictionary are dropped.
- On PostgreSQL, tables whose name needs quoting (`praps2_entretien_level-1`)
  were skipped by that drop and left behind; they are dropped too.
- The error message no longer says "changed since its last breakout" when the
  dictionary is configured for the first time.

### Upgrade

`git checkout v8.0.17 && docker compose up -d --build`, then save the breakout
configuration again (or run the breakout) for the dictionaries that failed.

---

## [8.0.16] - 2026-12-09 (branch `8.0.x`)

Breakout history instead of one log file per run.

### Added

- **Run history** (`cspro_breakout_runs`, created automatically): every
  breakout — scheduled, manual (Run button) or webhook — is recorded with its
  source, status (OK, up to date, failed), cases written, duration and a
  one-line summary or error. Consecutive runs with nothing to process, or
  failing with the same error, are folded into one line with a counter
  ("Up to date ×29"), so a dictionary checked every 15 minutes adds a handful
  of lines a day instead of ~100 files.
- **Breakout Logs tab** shows this history: source, status, cases written,
  duration and error message per run, filter by dictionary, option to hide the
  "nothing to process" lines. Log files written before this version stay
  listed until the retention removes them.
- **Breakout Health** shows the last runs of each dictionary as a strip of
  dots under "Last run" (green: cases written, grey: nothing to process,
  red: failed), so a one-off failure is told apart from a failure on every
  run.
- `csweb:breakout-run <DICT> [--source=manual|api] [--json]`: run and record
  the breakout of one dictionary (used by the Run button and the webhook).

### Changed

- **A log file is kept only when it is useful**: for runs that wrote cases or
  failed. Runs with nothing to process leave only their history line; of a
  repeated failure only the latest log is kept.
- **Automatic retention** (`BREAKOUT_LOG_RETENTION_DAYS`, default 30): log
  files of successful runs are deleted after that many days, those of failed
  runs after three times as many, history lines after six times as many. Old
  log files of runs that had nothing to process are deleted at the first
  clean-up. Runs at most once an hour, from the scheduler.
- `breakout-webhook.php` goes through the same path: its runs appear in
  Breakout Logs (they were written to `var/logs/` and listed nowhere), and its
  response adds `status`, `casesProcessed` and `summary`. A second call while
  the dictionary is already running answers `409 breakout_busy`.
- "Purge All" in Breakout Logs also empties the history of that scope.
- `log-reader-webhook.php` also lists and reads the breakout run logs
  (`var/logs/breakout/`), so the `logFile` returned by the breakout webhook can
  be read with it; `list` entries gain a `folder` field (`logs` or `breakout`).

### Upgrade

`git checkout v8.0.16 && docker compose up -d --build`. Optional:
`BREAKOUT_LOG_RETENTION_DAYS` in `.env` (default 30).

---

## [8.0.15] - 2026-11-25 (branch `8.0.x`)

### Fixed

- **Breakout stopped by an emoji or another 4-byte character** (error
  `1366 Incorrect string value: '\xF0\x9F…' for column …`). Breakout tables on
  MySQL were created in `utf8` (Doctrine's default, 3 bytes per character in
  MySQL). New tables are now created in `utf8mb4`, the connection uses
  `utf8mb4`, and each breakout converts the existing tables of its dictionary
  once (`ALTER TABLE … CONVERT TO CHARACTER SET utf8mb4`); tables already in
  `utf8mb4` are left alone. Fixed in place on this version on 2026-12-09.
- **Breakout stopped after a dictionary change on a MySQL or SQL Server
  target.** When a dictionary changes, its breakout tables are dropped and
  recreated; the drop was written in PostgreSQL syntax
  (`DROP TABLE "x" CASCADE`), so MySQL answered a syntax error and the
  breakout exited with code 255 before processing any case. The drop now uses
  the target's own quoting (MySQL with foreign-key checks off, PostgreSQL with
  `CASCADE`) and still only touches the tables of that dictionary.
- **Clear message when the breakout cannot rebuild a dictionary's tables.**
  The breakout log ended with a driver stack trace only. It now ends with one
  readable line, for example: "Breakout of PRAPS2_ENTRETIEN stopped.
  Dictionary PRAPS2_ENTRETIEN changed since its last breakout, so its tables in
  database "fraps2" must be recreated, but dropping table "…" failed: …".

### Upgrade

`git checkout v8.0.15 && docker compose up -d --build`. Nothing to change in
`.env`. A dictionary whose breakout failed this way is rebuilt at its next
run: its tables in the target database are recreated and all its cases are
written again.

---

## [8.0.14] - 2026-11-25 (branch `8.0.x`)

Webhooks for a server-side platform that must not hold a CSWeb account:
one token per webhook, and a new media webhook.

### Added

- **`media-webhook.php`**: list and read the media files uploaded by CSPro
  applications (audio, photos), with a token and no CSWeb user account.
  - `POST` with a JSON body: `{"action": "list" | "info" | "read", ...}`.
    The path travels in the body, never in the URL, so it never reaches an
    access log.
  - Limited to the folders in `MEDIA_WEBHOOK_PREFIXES` (media can live in
    several folders, e.g. `praps2/media/,sondage_audio/`) and the extensions
    in `MEDIA_WEBHOOK_EXTENSIONS`; `..`, absolute paths and symbolic links that
    leave those folders are refused (400 / 403).
  - `list` without a folder returns the allowed folders; `"recursif": true`
    lists the media of every sub-folder, each with its path ready for `read`.
  - `read` returns the content in base64 with the SHA-256 and MD5 of the whole
    file; files above `MEDIA_WEBHOOK_MAX_BYTES` (20 MiB by default) are read in
    pieces with `offset` and `longueur`.
  - **No deletion by default.** `delete` (to the CSWeb trash, restorable from
    the File Manager, or erased with `"definitif": true`) answers
    `403 delete_disabled` unless `MEDIA_WEBHOOK_ALLOW_DELETE=1`.
  - Every call is written to `var/logs/media-webhook.log` with a fingerprint
    of the path, never the path itself.
- **Acceptance tests** for the webhooks (`tests/webhooks/run-webhook-tests.sh`,
  43 checks, run by the new `Webhooks` workflow).

### Changed

- **One token per webhook**: `WEBHOOK_TOKEN_BREAKOUT`, `WEBHOOK_TOKEN_STATUS`,
  `WEBHOOK_TOKEN_SCHEMA`, `WEBHOOK_TOKEN_LOGS`, `WEBHOOK_TOKEN_MEDIA`. When a
  webhook's token is set, only that token opens it. When it is empty, the
  shared `BREAKOUT_WEBHOOK_TOKEN` still works, so nothing breaks on upgrade;
  the media webhook has no fallback and stays closed until
  `WEBHOOK_TOKEN_MEDIA` is set.
- **`.env.example` regrouped by feature**: the breakout target connection
  (direct / SSH tunnel) and the SQL Server image option now sit next to the
  breakout databases, `FILES_FOLDER` / `API_URL` / `MAX_EXECUTION_TIME` under
  Application, and the database network exposure under Security. No variable
  was added, renamed or removed by this move.
- A webhook with no token configured now answers **503** (was 500).
- Every webhook response carries `Cache-Control: no-store`.
- `WEBHOOK_RATE_LIMIT_PER_MIN` sets the webhook rate limit (default 60
  requests per minute per caller, as before).
- **Access logs no longer contain file paths.** CSPro apps upload media with
  the file name in the URL (`/api/files/.../{key}_AUDIO.m4a/content`), and file
  names often contain the respondent's case key. The Apache configuration of
  the image and the Apache / Nginx reverse-proxy templates now write
  `[path masked]` for `/api/files/` and `/file-manager/`, and no longer log
  the Referer.

### Upgrade

New variables in `.env` (see `.env.example`), all optional except for the
media webhook: `WEBHOOK_TOKEN_BREAKOUT`, `WEBHOOK_TOKEN_STATUS`,
`WEBHOOK_TOKEN_SCHEMA`, `WEBHOOK_TOKEN_LOGS`, `WEBHOOK_TOKEN_MEDIA`,
`WEBHOOK_RATE_LIMIT_PER_MIN`, `MEDIA_WEBHOOK_PREFIXES`,
`MEDIA_WEBHOOK_EXTENSIONS`, `MEDIA_WEBHOOK_MAX_BYTES`,
`MEDIA_WEBHOOK_ALLOW_DELETE`. Then
`git checkout v8.0.14 && docker compose up -d --build`. A reverse proxy
configured from the templates needs its access-log lines updated by hand.

---

## [8.0.13] - 2026-11-24 (branch `8.0.x`)

### Fixed

- **Breakout Health: "Global completion" showed 100.0% with cases still
  pending.** 3,881 processed out of 3,883 is 99.95 %, which rounded up to
  "100.0%" next to "Pending 2". Percentages are now rounded down (99.9 %), so
  100.0 % only ever means nothing is left to process. Same rule for the
  Completion column and for millions in the cards (2,999,999 shows 2.99M).

---

## [8.0.12] - 2026-11-24 (branch `8.0.x`)

### Fixed

- **Breakout Health: "Cases collected" and "Cases processed" looked equal when
  they were not.** The cards rounded to one decimal (3,798 and 3,772 both
  showed "3.8K") while Pending showed 26. Cards now show exact figures up to
  999,999 and millions with two decimals (2.91M); hovering shows the exact
  number. Pending in the table and side panel is exact too.

---

## [8.0.11] - 2026-11-24 (branch `8.0.x`)

Breakout Health opens instantly, whatever the number of dictionaries.

### Changed

- **Case counts are pre-computed in the background.** Counting cases in every
  source table and breakout target was done each time the dashboard opened;
  it is now done by a new command, `csweb:breakout-metrics`, and stored in a
  small table (`cspro_breakout_metrics`, created automatically, no upgrade
  step). The dashboard only reads that table. Measured with 100 dictionaries
  and 2.9 million cases (MariaDB, 2 vCPU):

  | | Before | 8.0.11 |
  |---|---|---|
  | Opening the dashboard | 10.4 s | 0.01 s |
  | Filtering (e.g. "Pending") | 11.4 s | 0.01 s |
  | Background recount (every 2 min) | — | 11 s |

- Counters are refreshed: every 2 minutes (cron in the Docker image); after
  each scheduled breakout, for that dictionary; by `csweb:scheduler-run` when
  they are older than 3 minutes (installs whose cron only runs the scheduler);
  and when **Refresh** is clicked.
- The toolbar shows how old the counts are ("Counts updated 1m ago") and
  "Updating counts…" while a recount runs; the page reloads its figures by
  itself when the recount ends.
- A dictionary whose breakout target was edited, or that was just added, is
  counted at once instead of waiting for the next recount.

### Upgrade

`git checkout v8.0.11 && docker compose up -d --build`. Nothing to change in
`.env`. Outside Docker, the existing `csweb:scheduler-run` cron is enough;
`*/2 * * * * php bin/console csweb:breakout-metrics` can be added for fresher
counts.

---

## [8.0.10] - 2026-11-23 (branch `8.0.x`)

Faster, smaller Docker image. Same application, same `.env`, same data.

### Changed

- **Multi-stage Dockerfile**: PHP extensions, Composer dependencies and
  front-end files are built in separate stages; the image that runs keeps
  runtime libraries only (no compiler, no `-dev` packages, no Node.js).
  Measured in CI (GitHub runner):

  | | Before | 8.0.10 |
  |---|---|---|
  | Image size | 395 MB | 206 MB |
  | Build from scratch | 125 s | 78 s |
  | Rebuild after a code change | full rebuild | 2 s |

- Build cache: apt cache mounts, Composer reinstalled only when
  `composer.lock` changes, code copied last; front-end files from pinned npm tarballs (SHA-256 checked) instead of `bower install`: no Node.js, npm or bower at build or run time;
  files copied with `--chown` (no second copy from `chown -R`).

### Added

- **`WITH_SQLSERVER`** in `.env` (default `1`): `0` builds without the SQL
  Server driver and never contacts packages.microsoft.com, for filtered
  networks (204 MB image). The driver itself is about 8 MB.
- CI workflow "Docker image": builds, starts the container, checks the PHP
  modules and files, and reports size and build times.

### Requires

- Docker with BuildKit (Docker Engine 23 or later, or `docker compose` v2),
  for the build cache mounts.

After updating: `docker compose up -d --build`, then `docker image prune -f`
to free the space of the previous image layers.

---

## [8.0.9] - 2026-11-20 (branch `8.0.x`)

### Added

- **"Schedule overdue" status**: a dictionary whose schedule is on but whose
  next run is more than 15 minutes in the past turns orange, with "late 2h"
  in Next run, even at 100 %. It means the scheduler is not running.
  Next run shows "off" when a configured dictionary has no active schedule.
- **"Hide empty"** (on by default, remembered per browser): hides
  dictionaries with no case and no breakout (menus, lookups, log-in
  screens), which only add noise on a large survey.

No database or `.env` change.

---

## [8.0.8] - 2026-11-20 (branch `8.0.x`)

### Added

- **Configure several dictionaries at once** (Settings → Data → Add
  Configuration): "Add other dictionaries to the same database" lists the
  dictionaries not yet configured, with a "Select all" box. They all get the
  target entered once (database type, host, port, database, user, password),
  each with its own tables prefixed by its name. Map report and additional
  options apply to the first dictionary only. The configurations are added
  one after the other; a summary lists those added and, for each failure,
  its reason.
- **Breakout Health shows the counts behind each percentage**: new
  "Total cases" (cases in CSWeb) and "Processed" (cases in the breakout
  target) columns, as exact numbers. Processed is highlighted when it is
  below the total, and shows "—" with the reason (not configured, target
  unreachable) when it cannot be counted.

No database or `.env` change: the page calls the existing `addSetting`
endpoint once per dictionary.

---

## [8.0.7] - 2026-11-20 (branch `8.0.x`)

### Fixed

- **"/bin/sh: 1: www-data: not found" every minute** in `scheduler-cron.log`
  and `backup-cron.log`. The cron file was installed twice: in `/etc/cron.d`
  (correct) and as www-data's own crontab, where the user field was read as a
  command. The breakout scheduler and the backups were not affected; only the
  logs filled up. Rebuild the image (`docker compose up -d --build`) to apply.

No database or `.env` change.

---

## [8.0.6] - 2026-11-14 (branch `8.0.x`)

Docker: the container waits for its database and reports its real health.

### Fixed

- **csweb-app was always "unhealthy"**: its health check called `/api/`, which
  has no route and always answered 404. It now calls `/api/server` (the first
  request CSEntry makes; 200, or 401 when a token is required) and, before the
  setup wizard has run, the setup page.
- **"Connection refused" at start-up** when CSWeb and MySQL start together
  (first boot, update, server reboot): the start-up checks ran before MySQL
  was ready. CSWeb now starts once MySQL is healthy, and the entrypoint waits
  up to 120 s for the metadata database before its checks.

No database or `.env` change. Run `docker compose up -d` once after updating
so the new health check and start order are applied.

---

## [8.0.5] - 2026-11-13 (branch `8.0.x`)

Breakout Health always answers, whatever the state of the breakout targets.

### Fixed

- **Breakout Health stayed on "Loading…" for 30 s or more** when a breakout
  target database did not answer (firewall, host down). The connect attempt
  is now capped at 3 s, an unreachable target is remembered for 60 s so the
  next loads answer at once, and each dictionary shows why its target cannot
  be reached (`target_status`, `target_error`).
- **Deleting a breakout configuration hung** on an unreachable target before
  removing it, and the page showed nothing on failure. Target connections are
  now capped at 10 s, the page says when the target tables were left in place,
  and any delete error is shown on screen.
- **Global completion showed 0 %** when a target was unreachable or some
  dictionaries were not configured. It is now measured on the dictionaries
  whose target answered.
- A failed dashboard request now shows an error with a **Retry** button
  instead of an endless "Loading…".

### Added

- Breakout Health: "Target unreachable" status filter (server side), side
  card and `dicts_unreachable` counter on the Cases processed tile.

No database or `.env` change.

---

## [8.0.4] - 2026-11-07 (branch `8.0.x`)

### Security
- **Database ports listen on 127.0.0.1 by default.** The MySQL metadata
  database, the local breakout databases (PostgreSQL, MySQL, SQL Server)
  and phpMyAdmin / pgAdmin were published on 0.0.0.0, and Docker bypasses
  the host firewall (UFW, firewalld): on a VM with a public IP they were
  reachable from the Internet. CSWeb reaches them over the Docker network,
  so nothing changes for the application. Set `DB_BIND_ADDRESS` or
  `ADMIN_TOOLS_BIND_ADDRESS` to `0.0.0.0` to expose them on purpose;
  an SSH tunnel is the safer way to reach them from another machine.

### Changed
- Docker build: skip pdo, mbstring and xml, which the PHP image already
  has, compile extensions on every CPU, and build pdo_sqlsrv only.

---

## [8.0.3] - 2026-11-07 (branch `8.0.x`)

### Security
- **CSRF protection on the admin screens.** The admin UI is
  authenticated by a cookie, which a browser also sends on a request
  forged by another site, and no CSRF token was checked: a page visited by
  a logged-in administrator could change or delete configurations,
  schedules, backups, users or roles. Every POST, PUT, DELETE and PATCH to
  the admin controllers now needs the page's CSRF token (X-CSRF-TOKEN),
  as on 8.1.x; requests without it get HTTP 403. API calls are not
  affected (they use an Authorization header).

### Changed
- Backup and Application Logs: confirmation dialogs translated from
  French to English, in line with the rest of the interface.
- `.env.example`: performance guidance from 8.1.x (apply with
  `docker compose up -d`, never `restart`; check with
  `csweb:check-config`; reference values) and a link to the sizing guide,
  replacing a reference to a file that does not exist.

---

## [8.0.2] - 2026-11-07 (branch `8.0.x`)

Admin screens brought to the 8.1.x level: simpler, consistent, readable.

### Added
- **Test connection** in Add and Edit Configuration: checks the engine,
  host, port, database and credentials before saving, and says why it
  fails (wrong password, unknown database, nothing listening on the port).
- Settings > Data opens the tab named in the URL (`#scheduler`, `#logs`,
  `#applog`), so a reload or a shared link keeps the same tab.
- A selective breakout run now ends with a one-line summary per
  dictionary (jobs processed and duration, or "already up to date").

### Changed
- Settings > Data: a DB Type badge (PostgreSQL, MySQL, SQL Server), the
  target port next to the host, and compact outline Edit / Delete buttons.
- Dates on the admin screens (Data, Scheduler, Backup, Application Logs)
  are shown in the browser's locale, e.g. "Nov 07, 2026, 10:38 AM", and
  still sort correctly.
- Row actions are single-line outline buttons with tooltips on the
  Scheduler, Breakout Logs and Backup screens.
- Breakout Health: search and status filters run on the server over every
  page, and the KPI cards follow the filter, with a **Filtered** badge.
- Backup: clickable cron shortcuts in English (same pattern as the
  Breakout Scheduler) instead of French help text, and a Help link.
- Shorter port placeholder in the configuration dialogs.

---

## [8.0.1] - 2026-11-07 (branch `8.0.x`)

Large-survey and census readiness for the 8.0 line (CSPro 8.0). Brings
over the 8.1.x fixes that do not depend on the CSWeb version.

### Fixed
- **Rate limiting blocked field teams sharing one public IP.** Logins
  were limited to 5 per minute per IP and API calls to 60 per minute per
  IP and route, shared by every tablet behind a carrier NAT or a training
  centre's Wi-Fi. Logins are now counted per account (5/min) under a
  per-IP ceiling (60/min), API calls per session (600/min), and all four
  limits are configurable from `.env` (`RATE_LIMIT_LOGIN_PER_USER`,
  `RATE_LIMIT_LOGIN_PER_IP`, `RATE_LIMIT_API_PER_MIN`,
  `RATE_LIMIT_UI_PER_MIN`). Load test, 40 enumerators with one account
  each: 3 cases/s and 36 of 40 logins refused before, 172 cases/s and no
  error after.
- **Breakout job claim.** Several workers per dictionary could take the
  same job or create two jobs over the same case range. The claim now
  runs under an exclusive lock per target and dictionary.
- **Breakout to MySQL and SQL Server targets**: identifiers are quoted
  by the target platform instead of PostgreSQL-style double quotes
  (SQLSTATE 1064 on MySQL).
- **Wide questionnaires on MySQL**: breakout tables use the DYNAMIC row
  format, avoiding InnoDB's 8126-byte row limit.
- **Breakout failures are visible**: a failing job is marked FAILED with
  a readable error message in the target `_cspro_jobs` table and the UI,
  and is retried on the next run.
- **Run now** records the exit code, file size and log of a schedule or
  a backup instead of staying "in progress".
- **Breakout Health** and the status webhook count breakouts started
  from the CLI or a webhook.
- **Sync and Map Report** read the prefixed breakout tables.
- **Processed Cases 0** on case-sensitive MySQL in Data Configuration.
- **https behind a reverse proxy** (trusted proxy headers).
- **Backups survive `docker compose up -d`** (new `csweb_backups` volume).
- `MYSQL_HOST_PORT` decoupled from the internal MySQL port.

### Added
- Sync load-test tool `tools/loadtest/csweb_sync_load.py` (Python 3, no
  dependency), compatible with the 8.0 and 8.1 case formats.
- CI runs on the `8.0.x` maintenance branch.

---

## [8.0.0] - 2026-05-06

First tagged release of the Community fork. Aggregates the work that
turned upstream CSWeb 8 into a Docker-friendly, multi-DB, ops-aware
deployment.

### Added

- **Breakout Health dashboard** at `/breakout/dashboard` — paginated
  per-dictionary status, KPI tiles, "Top problems" sidebar, optional
  Live mode (60 s refresh), Symfony cache backing (TTL 60 s, ~150x
  speedup over cold queries).
- New permission `ROLE_DASHBOARD_ALL` (id 11) plumbed end-to-end:
  `cspro_permissions` seed, `RolePermissions` constant, admin fallback,
  add/edit role UI, DataTable column, sidebar nav item.
- "Purge All" button on the Breakout Logs tab — wipes all log files in
  one click, scoped either globally or to the currently-selected
  dictionary.
- `BREAKOUT_CONNECTION_MODE` env switch (`direct` | `tunnel`) — `direct`
  passes host/port through unchanged, `tunnel` boots an `autossh` SSH
  forward at container startup so CSWeb can reach a database whose port
  is closed to the public internet.
- `BreakoutConnectionResolver` service — single source of truth that
  rewrites the effective host/port at connection time according to the
  active mode. Used by the dashboard service, the legacy breakout PDO
  path, and the standalone status webhook.
- Top-of-page banner on `/dataSettings` and inline reminders inside the
  Add / Edit Configuration modals when tunnel mode is active, so
  operators understand that hostname / port fields become cosmetic.
- Admin guide `docs-nextra/.../guides/admin/connection-modes.mdx` with
  a decision tree, full configuration matrices, and the migration
  playbook between modes.

### Changed

- **Webhook response shape unified** across the four root webhooks —
  every endpoint now returns `{success, data, error, meta?}` with a
  stable error-code catalogue (`missing_token`, `invalid_token`,
  `server_misconfigured`, `method_not_allowed`, `body_too_large`,
  `invalid_body`, `invalid_dictionary`, `invalid_filename`,
  `invalid_action`, `dictionary_not_found`, `file_not_found`,
  `file_not_readable`, `process_failed`, `breakout_failed`,
  `internal_error`, `rate_limited`).
- Pagination fields (`total`, `page`, `pages`, `limit`) move from the
  response root to a dedicated `meta` object.
- `dictionary-schema-webhook.php` register / unregister / status now
  accept `dictionary_name` in addition to `dictionary_id`, so external
  clients can reference dicts by symbolic name across environments.
- Sidebar item label "Dashboard" renamed to "Breakout Health" for
  clarity (avoids collision with the existing Data section).
- `composer.json` identity — package name, license, branch-alias updated
  to reflect the Community fork; no functional impact.
- `VERSION` file synchronised to `8.0.0`.

### Fixed

- `RoleController::addRole` was reading `settingsPermissions` (plural)
  while the JS posts `settingsPermission` (singular) — the Settings
  permission is now correctly persisted on role creation.
- `tablePrefix()` in the dashboard service used to strip `_DICT`
  anywhere in the name (`MY_DICTIONARY` became `MYIONARY`); now it
  strips only the trailing suffix.
- "Run now" from the dashboard sends `id=0`; we no longer create a
  phantom schedule row in `cspro_breakout_scheduler`.
- AbortController cancels in-flight summary / list fetches when the
  user paginates / filters / refreshes in quick succession, eliminating
  out-of-order rendering.
- `dictionary-schema-webhook.php::registerSchema` now wraps
  `schema_password` in `AES_ENCRYPT(?, 'cspro')` on insert / update,
  matching the read path used by the legacy breakout code.

### Security

- Removed the public, hardcoded fallback token (`kairos_breakout_2024`)
  from three of the four root webhooks. `BREAKOUT_WEBHOOK_TOKEN` is now
  mandatory; missing values yield a fail-fast `500 server_misconfigured`.
- 60 req / 60 s sliding-window rate limit applied uniformly to the four
  webhooks via the shared helper. 429 responses include a `Retry-After`
  header.
- POST bodies capped at 64 KB across the webhooks (413 `body_too_large`
  when exceeded) to bound JSON parser cost.
- `log-reader-webhook.php` now applies a strict allowlist
  (`^[a-zA-Z0-9._-]+\.log$`) plus a `realpath` containment check;
  blocks dotfiles, symlink escapes and any non-`.log` extension. Listing
  endpoint filters identically.
- `dictionary-schema-webhook.php::registerSchema` validates `host_name`
  against an RFC 952/1123 hostname or IP regex and rejects IPv4
  link-local `169.254/16` (cloud metadata SSRF surface).
- Stack traces no longer leak through error responses on the dashboard
  controller and the run-now scheduler endpoint; full details land in
  the server-side log only.
- `BreakoutStatusService` rejects dictionary names that don't match
  `^[A-Z0-9_]{1,64}$` before interpolating them into source / target
  table identifiers.
- `DataSettingsController::runNowSchedule` validates `dictName` with the
  same regex before constructing the breakout log file path.
- New `X-Robots-Tag: noindex, nofollow` emitted on every webhook
  response.
- New env var `BREAKOUT_WEBHOOK_VERBOSE` (default off): when off,
  `breakout-webhook.php` truncates `output` / `stderr` to the last 4 KB
  to limit log exfiltration via the API. The full content is always
  available in the persisted `data.logFile`.

### Removed

- The fallback default for `BREAKOUT_WEBHOOK_TOKEN` (was the public
  string `kairos_breakout_2024`). All four webhooks now require the
  variable to be set.

### Performance

- Symfony cache pool wraps `getStatusList`, `getGlobalSummary` and
  `getTopProblems` (TTL 30–60 s). Manual Refresh button passes
  `?nocache=1` to bypass the cache on demand.
- Per-request memoisation of source / target row counts — `COUNT(*)`
  is computed at most once per dict per HTTP request, even across the
  dashboard summary and the paginated list calls.
- Pool of PDO target connections keyed on
  `host|port|db_type|schema` — N dictionaries pointing to the same
  target schema reuse a single connection.
- `INFORMATION_SCHEMA.TABLES.TABLE_ROWS` fallback when a source
  dictionary table exceeds 5 000 000 rows, avoiding an expensive
  `COUNT(*)` for KPI computation.

### Migration notes (upgrading from any pre-8.0.0 build)

1. Set `BREAKOUT_WEBHOOK_TOKEN` in `.env` (e.g. `openssl rand -hex 32`).
   Without it, the four root webhooks return `500 server_misconfigured`
   at startup.
2. The `cspro_permissions` table gains row id 11
   (`name='dashboard_all'`). The Docker entrypoint inserts it
   idempotently at boot.
3. External clients of the four webhooks must adapt to the unified
   response shape (`{success, data, error, meta?}`) and to the stable
   error-code catalogue. Prior format with top-level fields and
   string `error` is gone.
4. Existing user sessions do **not** automatically gain
   `ROLE_DASHBOARD_ALL` — log out / log back in to refresh the cached
   roles. Admins receive it via the hardcoded fallback in
   `ApiKeyUserProvider`.

[Unreleased]: https://github.com/BOUNADRAME/csweb-community/compare/v8.0.0...HEAD
[8.0.0]: https://github.com/BOUNADRAME/csweb-community/releases/tag/v8.0.0
