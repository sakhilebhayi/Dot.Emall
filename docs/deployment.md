# Deploying Dot.Emall

Production is `https://emall.infodot.co.za`, on the shared cPanel account that also runs the other Dot apps. Everything goes through GitHub Actions, by hand: nothing deploys on a push.

> **Status.** These workflows were written and checked without access to the host. Nothing here has run against it. They stay inert until the checklist below is done: with no repository secrets the first SSH step fails and nothing is touched. See "What was and was not verified" at the end.

| Workflow | Runs | What it does |
|---|---|---|
| `ci.yml` | every PR and push; called by `deploy.yml` | The release gate: PHPUnit on in-memory SQLite and on PostgreSQL, the signed-in smoke check, the accessibility sweep, and (EA-6) PHPStan against a baseline, Pint, `composer audit` and `npm audit`. `deploy.yml` calls it with `uses: ./.github/workflows/ci.yml` and fails without it. |
| `drift.yml` | manual, **read-only** | Compares every tracked file of `main` with the host's copy (sha256) and prints counts and paths. Run it before the takeover. |
| `deploy.yml` | manual, `confirm=adopt` once, then `confirm=deploy` | See below. |

Merge order: the CI PR (#5) first, then the deploy-pipeline PR. If the deploy PR is merged into a base that does not have `ci.yml`, the run fails at the gate.

## Prerequisites (do these once; none is done by the pipeline)

1. **DNS.** An A or CNAME record for `emall.infodot.co.za` pointing at the cPanel host, and a valid TLS certificate (AutoSSL) so `https://emall.infodot.co.za` answers. The smoke check and `APP_URL` assume https.
2. **cPanel subdomain and docroot.** Create the subdomain `emall.infodot.co.za` with document root `~/emall.infodot.co.za`. Select PHP 8.4 or later for it (the code requires `^8.3`, CI runs 8.4, and Laravel issues the `BEGIN IMMEDIATE` transactions the SQLite database relies on only from PHP 8.4; `php artisan emall:db-check` fails on an older PHP) with the extensions Laravel and the database driver need (`pdo_sqlite`, `mbstring`, `intl`, `bcmath`, `curl`, `xml`, `zip`). The host needs `git`, `composer`, `rsync` and `flock`; it has no Node, which is why the build happens on the runner.
3. **Folder layout** (the layout already live for Dot.Mines and Dot.Dopemine and used by Dot.Central's bootstrap): the docroot is `~/emall.infodot.co.za`, the repository lives at `~/emall.infodot.co.za/emall` (that path is `DEPLOY_PATH`), and the docroot holds a front controller shim, a copy of `public/.htaccess` and symlinks into the app's `public/`:
   ```
   cd ~/emall.infodot.co.za
   cat > index.php <<'PHP'
   <?php require __DIR__.'/emall/public/index.php';
   PHP
   for t in build images fonts favicon-16x16.png favicon-32x32.png apple-touch-icon.png favicon.ico robots.txt; do ln -sfn "emall/public/$t" "$t"; done
   ```
   and, after the first adopt, `cp emall/public/.htaccess .htaccess`. This is the Dot.Central convention; I could not inspect the host, so confirm it against how `central.infodot.co.za` is wired. The pipeline itself guarantees `~/emall.infodot.co.za/build`, `fonts` and `images` (each a symlink into `emall/public/`, or a mirrored copy if a real directory is already there), and its smoke check requests the built CSS and JavaScript, both self-hosted font files (200 and more than 10 kB) and the logo images. Remove any "coming soon" `index.html` from the docroot, or it will win over `index.php`.
4. **An empty, prepared app folder** (first install only): create `~/emall.infodot.co.za/emall/` containing the `.env` (next item) and an empty `public/` directory. The adopt run turns it into a checkout of `main` without touching the `.env`, `storage/` or `database/`. The pipeline refuses to run without a `.env` and does not create one.
5. **Database.** Production runs on **SQLite** (about 2.2 MB in late 2026): `DB_CONNECTION=sqlite`, `DB_DATABASE=/home/<user>/emall.infodot.co.za/emall/database/database.sqlite` (an absolute path; create the empty file before the first `migrate`). Sessions, cache and the queue live in the same file. The settings concurrent writers need are the defaults in `config/database.php` (EA-3): WAL journal, a 5 s busy timeout, `synchronous=NORMAL` and `IMMEDIATE` transactions; leave the `DB_BUSY_TIMEOUT`, `DB_JOURNAL_MODE`, `DB_SYNCHRONOUS` and `DB_TRANSACTION_MODE` keys out of the host `.env` unless there is a reason. WAL keeps two companion files beside the database (`database.sqlite-wal`, `-shm`); never copy the database file alone while the site runs (see Rollback for a consistent copy). Every deploy ends by printing `php artisan emall:db-check`. PostgreSQL remains supported (`DB_CONNECTION=pgsql`; CI runs the whole suite on it and search then uses its full-text engine), but the deploy's database restore point is SQLite-only: on PostgreSQL take a `pg_dump` before every deploy yourself.
6. **The host `.env`** (mode 600, owner-written; the pipeline only forces `APP_DEBUG=false` and `APP_ENV=production` in it):

   | Key | Value |
   |---|---|
   | `APP_NAME`, `APP_URL` | `APP_URL=https://emall.infodot.co.za`. `.env.example` has a stale or `http://` address; the pipeline warns about `http://`. |
   | `APP_KEY` | `base64:` plus 32 random bytes, generated once (there is no `artisan` on the host before the first adopt, so use `php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'`). Keep a copy. |
   | `DB_*` | From item 5. |
   | `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` | `database` for all three (the tables ship with the default migrations). |
   | `MAIL_*` | Real SMTP. `.env.example` ships `MAIL_MAILER=log`, which sends nothing; sign-up verification and password resets need working mail. Use the same kind of SMTP account Dot.Doc uses (`no-reply@infodot.co.za`): `MAIL_MAILER=smtp`, host, port, username, password, `MAIL_FROM_ADDRESS`. |
   | `BROADCAST_CONNECTION` | `log`. See "Reverb" below. |
   | `LOG_CHANNEL`, `LOG_LEVEL` | `daily` and `info` are sensible. |
   | `INFODOT_REDEEM_URL`, `INFODOT_PLATFORM_KEY=emall`, `INFODOT_SERVICE_SECRET`, `INFODOT_REDEEM_TIMEOUT`, `INFODOT_PROVISION_USERS` | Sign-in through InfoDot. Present in `.env.example` once the open sign-in PR (#4) is merged; see item 8. |
   | `DKP_KEY_ID`, `DKP_SIGNING_KEY_PATH` | Optional. Signing key for the Dot Knowledge Pack (`platform.dkp.json`); leave blank to skip signing. The key file must live outside every web root. |

   The open storefront stack (#6, #7, #8) adds no new environment variables. One host step it does need: seller listing photos are stored on the `public` disk, so `php artisan storage:link` must have been run once on the host (its README says so), and the docroot needs a `storage` symlink to `<appdir>/public/storage` like the other public links. **This pipeline does not run `storage:link`** (it changes nothing under `public/` apart from `build/`): run it once by hand on a new host, and check that listing photos open.
7. **Repository secrets** (Settings, Secrets and variables, Actions, on `sakhilebhayi/Dot.Emall`; never printed by the workflows):

   | Secret | Value |
   |---|---|
   | `DEPLOY_HOST` | `emall.infodot.co.za` (used as the SSH host and as the docroot folder name `~/<DEPLOY_HOST>`). It must resolve to the cPanel server. |
   | `DEPLOY_USER` | The cPanel account (the other Dot apps use `infodotc`). |
   | `DEPLOY_SSH_KEY` | A private key whose public half is authorised for that account. A dedicated deploy key is better than a personal one. |
   | `DEPLOY_KNOWN_HOSTS` | The output of `ssh-keyscan -H emall.infodot.co.za` (`StrictHostKeyChecking=yes` makes a wrong or changed host fail closed). |
   | `DEPLOY_PATH` | Optional. Set it to `/home/<user>/emall.infodot.co.za/emall` for the first install; left unset, the app is the one `artisan` found within two levels of `~/emall.infodot.co.za`, which only works once the code is already there. |
8. **InfoDot sign-in.** The platform signs people in through InfoDot's redeem endpoint, which needs three things on the InfoDot side. As read from InfoDot `origin/main` on 2026-10-18: (a) `ECOSYSTEM_SECRET_EMALL` in InfoDot's `.env`, equal to this app's `INFODOT_SERVICE_SECRET` (generate with `php -r 'echo bin2hex(random_bytes(32));'`); (b) `'emall'` is **not yet** in the `service_secrets` list in InfoDot's `config/ecosystem.php`, so the redeem call refuses this platform until that list is extended (an InfoDot code change); (c) the registry entry `'emall' => [... 'active' => false]` must be flipped to `true` ("marking the platform live") once the site really answers, so the platform switcher and error pages list it. `ECOSYSTEM_TRUSTED_DOMAINS` already covers `infodot.co.za` subdomains.
9. **Other ecosystem wiring.** Emall does not send events to Dot.Notify on main or in the open stack. No `ANALYTICS_*` variables exist in this app (only the `DOT_ANALYTICS_URL` link in the shared registry), so Dot.Analytics needs nothing here.

## First deploy, in order

1. Merge the CI PR (#5), then this PR. Set the repository secrets (item 7).
2. Run **Drift Report** (`gh workflow run drift.yml`; on a fresh folder `DEPLOY_PATH` must be set, because there is no `artisan` to discover yet). It is read-only. On a brand-new empty folder it should report every file as absent; that is the expected answer.
3. Run **Deploy to Production** with `confirm=adopt` (`gh workflow run deploy.yml -f confirm=adopt`). The CI gate runs first, then: rollback copy, takeover into a checkout of `main` (a fresh folder prints its whole file list under "Tracked files that differ", which is noise, not a problem), `composer install --no-dev`, `APP_DEBUG=false` and `APP_ENV=production` forced, the staged frontend swapped in, the docroot `build/` link, the **list** of pending migrations (it does **not** run them), cache rebuild, `artisan up`, cron lines, smoke check.
4. Read the pending-migration list. Back up the database. Then run `confirm=deploy` (it migrates). On a brand-new empty database you may instead pass `-f confirm=adopt -f migrate=migrate` in step 3 and skip this one.
5. Finish the docroot wiring from item 3 if it was not done (`.htaccess` copy), re-run the smoke by running `confirm=deploy` again, then check the site by hand.
6. When the site answers and sign-in works, flip the registry flag in InfoDot (item 8c).

No seeder is run by any step; the first account arrives through InfoDot sign-in or registration.

## Every release after that

`gh workflow run deploy.yml -f confirm=deploy`, **from `main`** (the workflow refuses any other branch or tag). The run ships exactly the commit it started on: the gate tests that commit, the runner builds the frontend from it, and the host checks out that SHA (`git reset --hard <sha>`, never `origin/main`). If `main` moved after the run started, the host step stops **before** maintenance mode with "main moved since this run started"; the site keeps serving and you simply run the workflow again. The gate runs first; a red gate stops everything before the host is touched. A second run waits for the first (one concurrency group per platform, a running deploy is never cancelled; GitHub keeps at most one waiting run).

## What the cron and queue step installs

The account has **one shared crontab** for every Dot app. A concurrent write once wiped it, and a read that transiently answered empty once led a pipeline to write an empty crontab that killed Dot.Mines' scheduler for six weeks. So the step takes the shared lock (`flock` on `~/.dot-crontab.lock`, 120 s), reads the crontab with a retry (an empty answer is trusted only when the host says "no crontab for"; five empty or failed reads abort without writing), removes only lines carrying this app's marker `# dot-emall`, appends its own, writes, reads back and verifies that the other lines are unchanged and its own count is as expected, and restores the previous crontab if not.

The lines are chosen from the code that was just deployed, not hard-coded:

- `schedule:run` is installed when `artisan schedule:list` shows any task.
- `queue:work --stop-when-empty --tries=3 --timeout=90 --max-time=50` is installed when `app/` contains `ShouldQueue`, `->queue(` or `Queue::push/later`, and the host `.env` does not say `QUEUE_CONNECTION=sync`. It is cron-driven, not a daemon (shared cPanel cannot keep one running): each minute's worker drains the queue and exits, and never lives past about 50 seconds, so new code is picked up within a minute.
- If neither is needed the crontab is not written. If a later release removes the last task, the next deploy removes this app's lines.

For this release (EA-8 corrected this section, which still said "no cron lines at all"):

- `routes/console.php` schedules the unpaid-order expiry, the metrics snapshot, the ledger release, return escalation, the refund re-check, alert evaluation, thumbnails and the notice prune, and every notice (in-app and e-mail) is queued, so the deploy installs the **scheduler** line and the **queue worker** line.
- Under the essential-only cron order (`config/dot_cron.php`, `DOT_CRON_ESSENTIAL_ONLY`, on by default) only what sends mail or settles money keeps running: `queue:work`, the heartbeat, `orders:expire-unpaid`, `emall:release-ledger`, `emall:escalate-returns`, `emall:alerts-evaluate` and `emall:refunds-recheck`. `php artisan dot:cron-status` lists what is on and what is paused. **Paused: `emall:reconcile`, the metrics snapshot, search reindex, recommendations, discovery prune, the notice prune, thumbnails, and the nightly database snapshot.** Turn at least the reconcile and the database snapshot back on (`DOT_CRON_ESSENTIAL_ONLY=false`) before taking real orders: that is an owner decision (see `docs/programme/EA_FINAL_REPORT.md`).
- Critical events (a reconcile mismatch, a notice that failed every retry) are e-mailed to `EMALL_ALERT_EMAIL` when it is set, and always logged.

Each line is `* * * * * cd <app> && <absolute php> artisan ... > storage/logs/cron-*.log 2>&1 # dot-emall`, so the last output of each is in `storage/logs/cron-scheduler.log` and `storage/logs/cron-queue.log`. Every deploy log ends this step with `== crontab: N line(s) for # dot-emall installed, M other line(s) preserved`; **M must never shrink** between runs unless someone removed a line by hand.

## Reverb

`laravel/reverb` is a dependency and `.env.example` says `BROADCAST_CONNECTION=reverb`, but nothing in `app/`, `routes/` or `resources/js` broadcasts an event or subscribes with Echo. Reverb is a long-lived websocket server and shared cPanel cannot run one, so **the pipeline never starts, installs or supervises it**. Set `BROADCAST_CONNECTION=log` in the host `.env`. If a future feature needs real broadcasting, it needs a host that can run a daemon (or a hosted provider such as Pusher, which is a code and configuration change, not a pipeline change).

## A red run leaves the site down, on purpose

A failure **after** maintenance mode starts (code swap, `composer install`, migrations, caches) leaves the site in maintenance mode and prints the rollback copy's name. This is deliberate: an automatic rollback in the Dot.Agents pipeline fired after failures that never touched the server. A failure before maintenance mode (the gate, the build, SSH, the upload, a missing `.env`) leaves the site serving the previous release, and the log says so. A failure in the cron or smoke steps happens after `artisan up`, so the site is serving, but the run is red and the release is not confirmed healthy.

To recover: read the failing step's log, fix the cause, and **run the workflow again**; a successful run ends with `artisan up`. If you would rather go back, restore the rollback copy (below) and run `php artisan up`.

## Rollback

Every run leaves two restore points, both mode 600 in the account's home directory (outside every web root), the newest three of each kept:

- **Database: `~/dot-emall-db-<mode>-<UTC time>.sqlite`** (EA-3). Taken right **after** `artisan down` and **before** the code changes or any migration runs, with SQLite's `VACUUM INTO` through PHP's PDO (no `sqlite3` CLI needed). That gives a consistent copy even with the WAL in use, and the copy must pass `PRAGMA integrity_check` before the deploy goes on. If it cannot be taken (missing file, full disk, a failed check), the run brings the site straight back up on the previous release and fails without changing anything. The log line names it: `== Database restore point: ~/dot-emall-db-...sqlite (size, N tables, integrity ok)`.
- **Files: `~/dot-emall-<mode>-<UTC time>.tgz`.** Taken before maintenance mode: the app folder without `vendor/`, `node_modules/`, `storage/logs` and the build. It still contains the SQLite file, but that copy was made from a live database while the site was serving (and may lack what was still in `database.sqlite-wal`). **It is not the database restore point;** use the `.sqlite` snapshot.

To restore the database (for example after a bad migration):

```
cd ~/emall.infodot.co.za/emall
php artisan down                                   # already down after a failed run
DB=$(grep '^DB_DATABASE=' .env | tail -1 | cut -d= -f2- | tr -d '"')   # the live file
php -r '$c = new PDO("sqlite:".$argv[1]); $c->exec("VACUUM INTO ".$c->quote($argv[2]));' "$DB" ~/dot-emall-kept-before-restore-$(date -u +%Y%m%dT%H%M%SZ).sqlite   # keep what is being replaced (consistent, WAL included)
php -r '$c = new PDO("sqlite:".$argv[1]); echo $c->query("PRAGMA integrity_check")->fetchColumn(), PHP_EOL;' ~/dot-emall-db-<...>.sqlite   # must print ok
rm -f "$DB-wal" "$DB-shm"                          # the WAL belongs to the file being replaced
cp ~/dot-emall-db-<...>.sqlite "$DB" && chmod 600 "$DB"
php artisan emall:db-check                         # WAL comes back on the first connection
php artisan up
```

Restore the code to the matching release too (the snapshot holds the schema of the release **before** the run): either `git reset --hard <previous sha>` (the log's `== Current release:` line) or the tarball (`tar xzf ~/dot-emall-<...>.tgz -C ~/emall.infodot.co.za/emall`), then `composer install --no-dev` and rebuild the caches (`php artisan config:cache`, `route:cache`, `view:cache`, `event:cache`). Anything written between the snapshot and the restore is lost, which is why the snapshot is taken with the site down. The nightly encrypted copy (InfoDot `backups.yml`, also through SQLite's online-backup API) is the other restore point; it can be up to a day old.

On MariaDB the restore point is `~/dot-emall-db-<mode>-<UTC time>.sql.gz`, made with `mariadb-dump` and checked for every table before the deploy goes on. To restore: `php artisan down`, `gunzip -c <copy> | mariadb <database>`, `php artisan up`.

On PostgreSQL there is no automatic database restore point: take a `pg_dump` first. Host-only migration files found at deploy time are moved to `~/dot-emall-quarantine-<time>/`, never deleted.

## Reading the log

- **Actions run page.** Steps in order: Check the inputs, CI gate, Build the frontend, Set up SSH, Locate the app, Upload the built frontend, Deploy the code, Install the cron lines, Smoke-check. Host output lines start with `== `. `::error::` lines say what failed and whether the site is down.
- **On the host:** `storage/logs/laravel.log` (or the dated `laravel-*.log` when `LOG_CHANNEL=daily`), `storage/logs/cron-scheduler.log`, `storage/logs/cron-queue.log`, `crontab -l | grep '# dot-emall'`. This repository has no read-only log-tail workflow (InfoDot and Dot.Agents have `server-logs.yml`); adding one is a natural follow-up.
- **Smoke check lines:** `200 https://emall.infodot.co.za/`, `/login`, `/up`, the built CSS and JS under `/build/`, and `No debug page on POST /up (N bytes)`. A 404 on `/build/...` means the docroot is not serving the new build (see item 3). A debug page means `APP_DEBUG` is still on.

## Known limits

- The pipeline updates an install the owner has prepared; it does not create the `.env`, the database, the subdomain, the docroot shim or the DNS. There is no `bootstrap.yml` here (Dot.Central has one); the manual steps above stand in for it.
- The first `schedule:run` or queue worker finds whatever is already due or queued. On a brand-new database that is nothing.
- No Dot.Brain guardian health document and no scheduler heartbeat probe (so no `scheduler-watchdog.yml`). Database copies: the per-deploy SQLite snapshot (Rollback) and InfoDot's nightly encrypted backup.
- A shared cPanel host cannot run Reverb or any daemon (see above).
- `crontab -l` can transiently answer empty on this host; the step retries and refuses to write rather than guess. A red cron step is safe to re-run.
- Card payment is taken by Paystack (the app keeps the reference and result, never card details); order notices are queued and sent by the queue worker the deploy installs. This pipeline itself moves no money.

## What was and was not verified

Verified without a host: both workflows parse as YAML and pass `actionlint` 1.7.12 (with its embedded `shellcheck`); every embedded script block passes `bash -n`; `npm ci && npm run build` produces `public/build/manifest.json` (an entry CSS and JS); the app answers `/` 200, `/login` 200, `/up` 200 and `POST /up` 405 (1011 bytes, no debug page) when served locally with `APP_DEBUG=false`; and the host and cron scripts were run end to end against a **fake host on a developer machine** (temporary HOME, local git remote, SQLite, a fake `crontab` and `flock`): adopt of an empty prepared folder, a following deploy with migrations, a failure after maintenance mode (left down, then recovered by a re-run), and the cron step with foreign lines present, with transient empty reads, with permanently empty reads (refused, crontab untouched), with no crontab at all, and idempotently on a re-run.

Not verified (needs the real host and secrets): SSH, `rsync` and `flock` availability, the host's PHP version and extensions, the docroot wiring and `.htaccess` behaviour, `composer install` on the host, real database migrations, cPanel's `crontab`, the smoke checks against the real domain, and InfoDot sign-in.
