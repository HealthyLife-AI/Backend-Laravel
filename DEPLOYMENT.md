# Deployment (S6-04)

Current target: Taqat (`https://healthylife.apps.taqat.academy`), a
Dokku-based PaaS. This documents what launch actually requires
operationally — it does not change how the app deploys today (see
"Migrations" below for why).

## Required environment variables

Full reference: `.env.example` (every var below is documented there with
its own reasoning — this is just the checklist).

| Group | Vars | Notes |
|---|---|---|
| App | `APP_KEY`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` | `APP_DEBUG=false` in production — leaving it `true` leaks stack traces to API clients. |
| Website address | `FRONTEND_URL` | `https://healthylifecoach.app`. The links in the password-reset and e-mail-verification messages start with it, and so does the privacy-policy link when `CONSENT_POLICY_URL` is not set. If `CONSENT_POLICY_URL` is set, it needs the same domain (`https://healthylifecoach.app/privacy`). CORS needs no change (any origin, no cookies), Sanctum is not installed, and `SESSION_DOMAIN` stays unset: the website keeps its own session cookie, on its own domain. |
| Database | `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | |
| Auth | `JWT_SECRET`, `JWT_TTL`, `JWT_REFRESH_TTL` | `JWT_SECRET` must be distinct from `APP_KEY` and unique per environment — generate with `php artisan jwt:secret`, never copy the local one. |
| AI draft (S3-06, optional) | `OPENAI_BASE_URL`, `OPENAI_API_KEY`, `OPENAI_MODEL`, `OPENAI_TIMEOUT` | Blank = feature stays rule-based, fails closed, nothing breaks. |
| AI weekly summary (S5-03, optional) | `OPENAI_SUMMARY_*` | Falls back to the `OPENAI_*` vars above when blank — set only if you want the two features on separate quotas. |
| Admin account (optional) | `ADMIN_EMAIL`, `ADMIN_PASSWORD`, `ADMIN_NAME` | `db:seed` creates the admin panel login only when both email and password are set. No default is shipped. See "Seeding" below. |
| Demo account (leave unset in production) | `DEMO_NUTRITIONIST_PASSWORD` | `db:seed` creates `nutritionist@example.com` only when this is set, or when `APP_ENV=local`. Leave it unset on Taqat. |
| Scheduler | `SCHEDULE_TIMEZONE`, `SCHEDULE_SELF_TRIGGER` | See "Scheduler" below. |
| Patient consent (BR-17) | `CONSENT_VERSION`, `CONSENT_POLICY_URL` | Set both explicitly. `CONSENT_VERSION` (e.g. `2026-10-01`) is the privacy-policy version patients must accept before the app's data endpoints open; change it when the policy text changes and every patient is asked again. `CONSENT_POLICY_URL` is the dashboard's public `/privacy` page, e.g. `https://healthylifecoach.app/privacy`. **If either is missing nothing breaks**: the version falls back to `2026-10-01` and the URL to `FRONTEND_URL` + `/privacy` (or none if `FRONTEND_URL` isn't set either), and the admin overview shows a warning until both are set. |
| Meal times (optional, BR-16) | `MEAL_TIME_BREAKFAST` (`05:00-10:59`), `MEAL_TIME_LUNCH` (`11:00-16:59`), `MEAL_TIME_DINNER` (`17:00-22:59`) | Used to infer the meal type of an off-plan log sent without one; any other time is a snack. |
| Patient log limits (optional) | `LOG_EDIT_WINDOW_DAYS` (7), `LOG_LATE_AFTER_DAYS` (7), `LOG_REJECT_AFTER_DAYS` (90) | How long a patient may edit/delete their own entry; after how many days a new entry is accepted but marked late; after how many it is refused (a wrong device clock). `LOG_EDIT_WINDOW_HOURS` and `LOG_BACKDATE_LIMIT_DAYS` are no longer read — remove them if you set them. |
| Error tracking (optional) | `SENTRY_LARAVEL_DSN`, `SENTRY_ENVIRONMENT` (e.g. `production`), `SENTRY_TRACES_SAMPLE_RATE` (`0` = errors only) | Off unless the DSN is set. `send_default_pii` is always false; `App\Support\SentryScrubber` drops every request body (health data, passwords), the Authorization and Cookie headers, query strings and the user. The dashboard has its own DSN: `NEXT_PUBLIC_SENTRY_DSN` (Vercel), same scrubbing. |
| Reverse proxy (B1) | `TRUSTED_PROXIES` | The exact address of Taqat's proxy, e.g. `10.0.3.17` (comma-separated IPs or CIDRs if there are several). Only requests from it have their `X-Forwarded-For/-Proto/-Host/-Port` believed, so the real client IP (rate limits, consent records) and `https://` in generated URLs. `*` is refused at boot. Empty = trust nothing (client IP = the proxy for everyone). See "Trusted proxy" below. |
| Push notifications (S5-06, optional) | `FIREBASE_CREDENTIALS_JSON_BASE64` | ⚠️ **Use this form, not `FIREBASE_CREDENTIALS_JSON`.** The raw-JSON form broke login/register outright on this project's own Taqat deployment — its unescaped `"` characters corrupted Taqat's env-var storage before the app could even log an exception. Base64's alphabet (`[A-Za-z0-9+/=]`) is immune to that class of failure. Verify with `GET /api/v1/system/ai-status` and `/system/fcm-status` after any redeploy — see below. |

After any deploy that touches these, confirm the running container
actually received them — setting a var in a dashboard does not prove the
process picked it up:

```
GET /api/v1/system/ai-status         # draft + summary LLM config, never the key
GET /api/v1/system/fcm-status        # which Firebase credential source is active
GET /api/v1/system/scheduler-status  # when the scheduled jobs last ran
```

**These three are admin-only** (a nutritionist or patient token gets `403`).
Get an admin access token by logging in with the `ADMIN_EMAIL` / `ADMIN_PASSWORD`
you set for the seed (see "Seeding" below), then pass it as a bearer token:

```
TOKEN=$(curl -s -X POST https://healthylife.apps.taqat.academy/api/v1/auth/login \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"email":"<ADMIN_EMAIL>","password":"<ADMIN_PASSWORD>"}' | jq -r .access_token)

curl -s -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  https://healthylife.apps.taqat.academy/api/v1/system/ai-status
```

The token lasts `JWT_TTL` (minutes); log in again when it expires.

### Trusted proxy (TRUSTED_PROXIES)

The app runs behind Taqat's proxy, so every request reaches PHP from the
proxy's address. To set it, and to re-check it after any Taqat redeploy or
container move (the address can change):

1. Call `GET /api/v1/system/scheduler-status` with an admin token (above) and
   read the `request` block:
   - `remote_addr`: the address the request came from = the proxy. This is the
     value for `TRUSTED_PROXIES`.
   - `client_ip`, `scheme`: what the app currently believes (before the variable
     is set: the proxy's address and `http`).
   - `trusted_proxy_match`: `true` once `TRUSTED_PROXIES` covers `remote_addr`.
2. Set `TRUSTED_PROXIES=<remote_addr>` on Taqat and redeploy.
3. Call it again: `trusted_proxy_match: true`, `client_ip` = your own public
   address, `scheme: https`, and paginated responses' `links` start with
   `https://`.

**`trusted_proxy_match: false` while `TRUSTED_PROXIES` is set means the proxy
address changed**: every user is sharing one IP again (rate limits, consent
records). Repeat steps 1–3. Never use `*`: it would let anyone who can reach
the app port forge `X-Forwarded-For`, and the app refuses to boot with it.
 Don't paste a
real password into a shell that keeps history, or use `read -s` to prompt for it.

## Performance

Not yet confirmed either way whether Taqat's build runs these — same
honesty as the Migrations section below. Verified locally against this
exact codebase before recommending, not assumed safe:

```
composer install --no-dev  # optimize-autoloader:true in composer.json already applies here
php artisan config:cache
php artisan route:cache
```

Both cache commands were tested against this repo (231/231 tests still
pass under a cleared cache, and a live `php artisan serve` boot, login,
and `/system/ai-status` call all behaved identically under a cached one)
before writing this. Two things make them safe here specifically —
check both again if either changes before adding this to a deploy step:

- No `env()` call anywhere outside `config/*.php` (`config:cache` freezes
  `env()` to null everywhere else, which silently breaks any code that
  reads it directly — this codebase doesn't).
- Every route in `routes/api.php` is a controller class + method, never a
  closure handler (`route:cache` can't serialize a closure route).

**Always run `config:clear` and `route:clear` after testing these
locally** — a leftover `bootstrap/cache/config.php` gets loaded by every
subsequent `artisan` command, including `php artisan test`, ahead of
`phpunit.xml`'s own environment overrides. (Already gitignored —
`bootstrap/cache/.gitignore` — so this can't reach the repo by accident,
but it can still corrupt your own local dev/test session until cleared.)

OPcache is a PHP-level setting. For the production web process (PHP's
built-in server, CLI SAPI) it is switched on by `.php/opcache.ini`, loaded
through `bin/web.sh`, and `php artisan optimize` runs there too — see
`docs/production.md` for the process model, the worker count and the commands
that verify both after a deploy. (The Procfile mentioned further down this
file as missing exists now: `web` and `release` are in it.)

Upload limits (X-11): `.php/uploads.ini`, loaded the same way, raises
`upload_max_filesize` to 11M and `post_max_size` to 12M for medical reports
(up to 10 MB) and turns off `display_errors`. The deploy log prints the
values in effect ("Upload limits: ..."). The proxy in front of the app must
allow the same body size; on Dokku:
`dokku nginx:set <app> client-max-body-size 12m` then
`dokku proxy:build-config <app>`.

## Scheduler (alerts, log reminders, weekly AI summaries)

**No cron needed anymore (2026-09-27).** The three jobs now also run with
no cron at all: every request that reaches the app checks (at most once a
minute) whether a job's slot has passed without a run, and if so runs it
*after* the response is sent — `RunOverdueScheduledTasks` middleware →
`App\Services\Scheduling\SelfScheduler`. Commands record their own runs,
so cron and this path never repeat each other. Catch-up rules: alerts and
weekly summaries run late rather than never (both idempotent); reminders
only within 3 hours of 20:00, otherwise that evening is skipped. Saving a
meal log, body-composition reading or health profile also re-evaluates
that client's alerts immediately. Times are read in `SCHEDULE_TIMEZONE`
(default `Asia/Riyadh`; the app itself stays UTC). Disable with
`SCHEDULE_SELF_TRIGGER=false`.

Limit: jobs only catch up when *something* hits the app. With zero
traffic for days, nothing runs until the next request — the cron below is
still the way to get exact, traffic-independent timing.


**Real production gap, closed by this doc + `app.json`, not previously
wired anywhere**: `bootstrap/app.php`'s `withSchedule()` registers three
jobs (`alerts:evaluate` 06:00 daily — S5-01/FR-20, `notifications:send-log-reminders`
20:00 daily — S5-06/FR-22, `ai-summaries:generate-weekly` Mondays 07:00 —
S5-04/FR-21), but Laravel's scheduler does nothing on its own — something
outside the app must call `php artisan schedule:run` every minute. Nothing
in this repo did that before this doc: no `Procfile`, no `app.json`, no
CI/CD step. S6-11 ("End-to-end core loop verification") requires a real
alert to fire in production before pilot onboarding (S6-12) begins, which
is not verifiable without this wired up.

**Fix, root-caused at the platform level (Taqat is Dokku-based)**:
`app.json` at the repo root now declares a `cron` entry:

```json
{
  "cron": [
    { "command": "php artisan schedule:run", "schedule": "* * * * *" }
  ]
}
```

This is read by the [`dokku-cron`](https://github.com/dokku/dokku-cron)
plugin and registered automatically on every deploy — no code change,
no manual cron editing, survives redeploys. **Requires confirming the
`dokku-cron` plugin is actually installed on Taqat's Dokku host** —
ask Taqat, or check after the next deploy with the verification steps
below.

**Fallback, if `dokku-cron` is not available on Taqat**: a host-level
crontab entry that shells into the running container (needs SSH access
to the Dokku host itself, not the app container):

```
* * * * * dokku run <app-name> php artisan schedule:run >> /dev/null 2>&1
```

**Verification after any deploy that touches this**:

1. Confirm the 3 jobs are registered app-side: `php artisan schedule:list`
   — should print all three with correct next-due times.
2. Confirm the platform actually fires it: `dokku cron:list <app-name>`
   (if using the plugin) or `crontab -l` on the Dokku host (fallback path)
   — should show the `schedule:run` entry.
3. Confirm the 06:00 job actually ran (it recomputes every active
   client's adherence status, then evaluates the alerts). Any morning
   after 06:00 Riyadh (03:00 UTC), use either check:
   - **Admin overview**: log in as the admin. Under the page title,
     "آخر فحص يومي" shows today's date and time, how many patients were
     checked and how many statuses changed. A warning appears instead if
     the last run is older than a day or never happened.
   - **API**: `GET /api/v1/system/scheduler-status` with an **admin**
     token (log in with `ADMIN_EMAIL`, see "Required environment variables"
     above; any other role gets `403`). `jobs.alerts.last_ran_at` should be today at about
     03:00 UTC, `overdue` should be `false`, and `last_result` shows the
     counts (`patients`, `status_changes`, `stable`, `declining`,
     `stopped_logging`, `failures`).

   ```
   curl -s -H "Authorization: Bearer <admin_access_token>" -H 'Accept: application/json' \
     https://healthylife.apps.taqat.academy/api/v1/system/scheduler-status
   ```

   Telling cron apart from the self-trigger: if `last_ran_at` is close to
   03:00:00 UTC, cron fired it. If it is later (for example the first
   request of the morning, at 07:40), cron is not running and the
   self-trigger caught it up; check `dokku cron:list <app>` (step 2).
   `failures` above 0 means one or more patients failed; the errors are
   reported through Laravel's exception handler with the subscriber id.

These markers live in the cache store (`CACHE_STORE=database` on Taqat),
which every container shares. The command also writes one `Log::info` line
per run ("Daily check: …"), but with the default `LOG_STACK=single` that
line goes to a file inside the one-off cron container and is lost with it.
Set `LOG_STACK=stderr` if you want it in `dokku logs <app>`.

## Seeding (food catalog, admin account)

**Nothing in this repo runs `db:seed` on deploy.** Checked on 2026-09-28:
there is no `Procfile`, no release step and no buildpack/nixpacks config.
`app.json` only declares the scheduler cron. The `setup` script in
`composer.json` runs `migrate --force` only, and it is a local
convenience, not a deploy hook. `README.md` tells a developer to run
`php artisan migrate --seed` by hand. Earlier seeder comments claiming
"Taqat runs `db:seed --force` on every deploy" were wrong and have been
corrected.

Git history does show that `db:seed --force` has run on Taqat before.
Commit 73f154a says the seeder crashed "on the Taqat deploy", and commit
ec15206 says production ended up with two copies of every admin dish.
Whether Taqat's platform or a person ran it is not recorded, so treat
seeding as a **manual step** until a Taqat build log shows otherwise. No
`Procfile` or release step is added for it without a separate decision.

### What `db:seed` does

`DatabaseSeeder` runs, in order:

1. `RolesAndPermissionsSeeder`: roles and permissions (idempotent).
2. `ArabicFoodSeeder`: 58 curated Arabic dishes, `source = admin`,
   matched on a stable `seed_key`. It is insert-only: it adds a dish only
   when no row has its key, so admin edits and renames survive. A dish
   that the admin deletes is kept as a hidden `status = rejected` row, so
   it does not come back.
3. `UsdaFoodSeeder`: the full USDA SR Legacy catalog from the committed
   `database/data/usda_sr_legacy_foods.csv` (7,793 foods, ~690 KB), plus
   Arabic names for 144 of them from `database/data/usda_arabic_names.csv`.
   It inserts in batches of 500. It only inserts `usda_fdc_id`s that have
   no row yet, and only fills an Arabic name that is still empty, so
   admin edits survive. A USDA food that the admin deletes is kept as a
   hidden `status = rejected` row, so the seeder skips it and it does
   not come back. The raw 36 MB USDA download is not needed on the server.
4. Admin account: created only when `ADMIN_EMAIL` and `ADMIN_PASSWORD`
   are both set. It uses `firstOrCreate`, so an existing admin's password
   is never reset.
5. Demo nutritionist `nutritionist@example.com`: created only when
   `DEMO_NUTRITIONIST_PASSWORD` is set or `APP_ENV=local`. A local run
   without the variable gets a random password, printed once. It is
   never created on Taqat unless that variable is set there.

Measured on local MySQL, the first run on an empty database takes about
8.5 s in total (`UsdaFoodSeeder` ~7.0 s, `ArabicFoodSeeder` ~0.3 s). A
re-run takes about 3.7 s and adds nothing.

### Running it on Taqat

Set `ADMIN_EMAIL` and `ADMIN_PASSWORD` in the Taqat dashboard first (never
in a committed file), then:

```
dokku run <app> php artisan migrate --force
dokku run <app> php artisan db:seed --force
```

### Post-deploy check

1. Log in with `ADMIN_EMAIL`. You land on the admin overview, which proves
   the admin account exists.
2. The "Approved foods" tile shows **at least 7,851** (7,793 USDA + 58
   curated dishes). It is higher by the number of admin-added and
   approved nutritionist foods on that database. The 7,856 seen on the
   developer's local database is 7,851 + 5 local test rows.
3. The catalog breakdown shows 7,793 USDA foods.
4. As a nutritionist, search "موز". "موز طازج" (89 kcal) comes first.
5. `nutritionist@example.com` does not exist, unless you set
   `DEMO_NUTRITIONIST_PASSWORD` on purpose (see below).

### The demo account on Taqat

Before this change, `db:seed` created `nutritionist@example.com` with the
password `password` in every environment, and seeding has run on Taqat
(see above). Assume that account **exists on Taqat with that password**
until you check.

Changing a password does **not** end existing sessions by itself. Refresh
tokens are separate rows in `refresh_tokens`, and nothing revokes them on a
password change, so revoke them right after the change. An access token
that was already issued stays valid until it expires (`JWT_TTL`, 15
minutes by default). It cannot be revoked.

Run these in order:

```
# 1. Backup first (see "Backups" for the exact plugin command on Taqat)
dokku mysql:export <database-name> > backup-$(date +%F).sql

# 2. Open tinker in a one-off container
dokku run <app> php artisan tinker
```

Inside tinker:

```
// 3. Find the account and count the patients it owns
$u = App\Models\User::where('email', 'nutritionist@example.com')->first();
$u?->id;
DB::table('subscribers')->where('nutritionist_id', $u?->id)->count();

// 4a. Keep it: set a new password, then revoke every refresh token
$u->password = 'CHOOSE-A-LONG-RANDOM-PASSWORD';   // hashed by the model's cast
$u->save();
app(App\Services\Auth\RefreshTokenService::class)->revokeAllForUser($u);
DB::table('refresh_tokens')->where('user_id', $u->id)->whereNull('revoked_at')->count();   // must be 0

// 4b. OR remove it, only if the patient count in step 3 is 0
$u->delete();
```

If step 3 returns `null`, the account does not exist and there is nothing
to do. Deleting a user cascades to every patient it owns
(`subscribers.nutritionist_id`) and every plan it created
(`meal_plans.created_by`). If the patient count is above 0, use 4a.

## Migrations

**Open item, not resolved by this doc**: the exact mechanism that runs
`php artisan migrate` on a Taqat deploy is not confirmed. There is no
`Procfile` in this repo (`app.json` only declares the scheduler cron), and
migrations have apparently been
applying on `git push` to Taqat regardless — most likely Taqat's buildpack
auto-detects a Laravel app and runs migrations as part of its own
build/release step, but this has not been verified against an actual
Taqat build log.

Action for next deploy: check the Taqat build log after pushing a commit
that includes a new migration, and confirm the migration actually ran
(e.g. query `information_schema.migrations`-equivalent, or just hit an
endpoint that depends on the new column). If it turns out migrations are
NOT running automatically, the standard fix is a `Procfile` with a
`release: php artisan migrate --force` line — deliberately not added this
round, since the current process is apparently already working and
changing deploy behavior blind is a worse risk than the status quo.

### Verifying the phase-1 migrations on MySQL

The patient-app phase-1 batch adds seven migrations (in this order):

| Migration | What it does | Backfill |
|---|---|---|
| `2026_09_29_100000_add_client_code_counter_to_users_table` | `users.client_code_counter` (last patient code issued) | each nutritionist's counter starts at the highest `PT-<n>` they already have (default 100 for none), so their next patient continues after it |
| `2026_09_29_110000_add_meal_type_to_meal_logs_table` | `meal_logs.meal_type` | on-plan logs get their plan meal's name; off-plan logs stay `NULL` |
| `2026_09_29_120000_add_gender_and_whatsapp_to_nutritionist_profiles_table` | `gender`, `whatsapp_number` | none (both `NULL`) |
| `2026_09_29_130000_create_patient_consents_table` | new table | none |
| `2026_09_29_140000_create_patient_deletion_notices_table` | new table | none |
| `2026_09_29_150000_add_is_late_to_patient_entries` | `meal_logs.is_late`, `body_composition_readings.is_late` (BR-19) | `true` where the row was created more than 7 days after its date (`logged_at`, or the end of `recorded_at`); clinic readings stay `false` |
| `2026_09_29_160000_add_edited_at_to_patient_entries` | `meal_logs.edited_at`, `body_composition_readings.edited_at` (BR-15) | none (`NULL`: no past update is known to be a patient edit) |

They were verified on SQLite and on MariaDB 10.11. Run this on **your local
MySQL, in a scratch database, before deploying** to check the backfills and the
rollbacks there. Nothing below touches a real database; use your own MySQL
user and port.

```bash
# 0. A scratch database (drop it at the end).
mysql -u root -p -e "DROP DATABASE IF EXISTS hl_verify; \
  CREATE DATABASE hl_verify CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

# Point artisan at it. These shell variables override .env for this terminal only.
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=hl_verify \
       DB_USERNAME=<your-mysql-user> DB_PASSWORD=<your-mysql-password> DB_URL=
M="mysql -u$DB_USERNAME -p$DB_PASSWORD -h$DB_HOST -P$DB_PORT $DB_DATABASE"

# 1. Build the schema, then roll the seven phase-1 migrations back so the database
#    looks like production does today.
php artisan migrate --force
php artisan migrate:rollback --step=7 --force
php artisan migrate:status | tail -9      # the seven above must say "Pending", everything else "Ran"

# 2. Plant legacy rows: two nutritionists, patients PT-101 / PT-103 / PT-107 and one
#    non-PT code, four meal logs (two on-plan against a dinner and a breakfast
#    item, two off-plan, one of them entered 10 days late) and three readings.
$M < database/verify/phase1-legacy-fixture.sql

# 3. Apply the batch.
php artisan migrate --force

# 4. Check the backfills.
$M -e "SELECT id, client_code_counter FROM users WHERE id IN (901, 902) ORDER BY id"
$M -e "SELECT id, meal_item_id, meal_type FROM meal_logs ORDER BY id"
$M -e "SELECT table_name, column_name, column_type, is_nullable FROM information_schema.columns
       WHERE table_schema = DATABASE() AND ((table_name = 'nutritionist_profiles' AND column_name IN ('gender','whatsapp_number'))
       OR (table_name = 'meal_logs' AND column_name = 'meal_type')) ORDER BY table_name, column_name"
$M -e "SHOW TABLES LIKE 'patient_%'"
$M -e "SELECT id, is_late FROM meal_logs ORDER BY id"
$M -e "SELECT id, source, is_late FROM body_composition_readings ORDER BY id"
```

Expected from step 4:

```
-- client_code_counter: 901 = highest PT number (PT-101, PT-103, PT-107; "OLD-9" is ignored),
--                      902 has no patients, so it keeps the default
id   client_code_counter
901  107
902  100

-- meal_type: 6001 sits in the dinner meal, 6002 in the breakfast meal, 6003 is off-plan
id    meal_item_id  meal_type
6001  5001          dinner
6002  5002          breakfast
6003  NULL          NULL
6004  NULL          NULL

-- new columns (all nullable) and tables
meal_type        enum('breakfast','lunch','dinner','snack')   YES
gender           enum('male','female')                        YES
whatsapp_number  varchar(20)                                  YES
patient_consents
patient_deletion_notices

-- is_late: only the entries made more than 7 days after their date
id    is_late
6001  0
6002  0
6003  0
6004  1
id    source           is_late
7001  self-reported    1
7002  self-reported    0
7003  clinic-analyser  0
```

```bash
# 5. Roll the batch back and check it leaves nothing behind and loses no data.
php artisan migrate:rollback --step=7 --force
$M -e "SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE()
       AND ((table_name = 'nutritionist_profiles' AND column_name IN ('gender','whatsapp_number'))
       OR (table_name = 'meal_logs' AND column_name = 'meal_type')
       OR (table_name = 'users' AND column_name = 'client_code_counter')
       OR column_name IN ('is_late', 'edited_at'))"   # expect: no rows
$M -e "SHOW TABLES LIKE 'patient_%'"                                         # expect: no rows
$M -N -e "SELECT COUNT(*) FROM meal_logs; SELECT COUNT(*) FROM subscribers"   # expect: 4 and 4

# 6. Apply again: the backfills must give the same answers as in step 4.
php artisan migrate --force
$M -e "SELECT id, client_code_counter FROM users WHERE id IN (901, 902) ORDER BY id"
$M -e "SELECT id, meal_type, is_late FROM meal_logs ORDER BY id"

# 7. Add patients to a nutritionist who ALREADY has patients (901 has PT-101, PT-103, PT-107).
#    This calls the same allocator POST /clients uses, inside a transaction, the way the app does.
next_code() { php artisan tinker --execute="echo DB::transaction(fn () => app(App\\Services\\Clients\\ClientCodeAllocator::class)->next(App\\Models\\User::find($1))), PHP_EOL;"; }
next_code 901     # expect PT-108 (continues after their highest, PT-107)
next_code 901     # expect PT-109
next_code 902     # expect PT-101 (nobody yet: starts at the beginning)
$M -e "DELETE FROM users WHERE id = 913"   # delete a lower-numbered patient (PT-103)...
next_code 901     # expect PT-110, never PT-103 or a repeat
$M -e "SELECT id, client_code_counter FROM users WHERE id IN (901, 902) ORDER BY id"   # expect 901 -> 110, 902 -> 101

# 8. Clean up, and unset the variables so this terminal stops pointing at the scratch database.
mysql -u root -p -e "DROP DATABASE hl_verify"
unset DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD DB_URL M
```

Note: the counter is initialised from the patients that exist *when the migration
runs*. Rolling back and re-applying recomputes it from them, so it forgets numbers
that had already been issued to since-deleted patients; that is only a concern
when rolling back on a database that is already in use.

For the real deploy: take the backup from the "Backups" section first, then
`php artisan migrate --force`. `migrate:rollback --step=7` undoes exactly this
batch if it has to be undone (it loses the patient-consent records and deletion
notices created since, `meal_type`, and the late and edited marks).

## Backups

**Also unconfirmed**: whether Taqat's MySQL is a managed database with
its own snapshot/backup feature, or a plain container with nothing
backing it up. Check the Taqat dashboard's database panel for a
snapshots/backups tab before assuming there is nothing — do not run the
manual export below on the assumption it's the only copy if a managed one
already exists.

Safe manual runbook either way (Dokku's own MySQL plugin command — confirm
the exact plugin/command name against the Taqat dashboard, since this
project's provisioning is not confirmed):

```
dokku mysql:export <database-name> > backup-$(date +%F).sql
```

Recommended cadence: daily, kept for at least 2 weeks, before Sprint 6's
pilot onboarding (S6-12) puts real client data in this database for the
first time — up to that point every environment has held only test/demo
data, so backup pressure changes materially at that point.

## Rollback

`php artisan migrate:rollback` is **not** uniformly safe in this
migration history. Three are known NOT reversible without a data-loss
review first:

- `2026_09_14_090000_reclassify_adherence_status_by_direction.php` —
  its `down()` exists, but the old `on_track`/`needs_attention` split was
  never recorded before being collapsed to `NULL`; rolling back recovers
  the enum values, not the original data.
- `2026_09_10_100000_dedupe_admin_seeded_foods.php` — `down()` is
  deliberately empty; it deleted true duplicate rows, which cannot be
  un-deleted.
- `2026_09_06_092430_make_email_nullable_on_users_table.php` — its
  `down()` re-adds `NOT NULL`, which will fail outright once any client
  (created with no email, by design — see PRD F-1) exists in the table.

Every other migration in `database/migrations/` is a plain additive
`up()`/`down()` pair and rolls back safely. Take a backup (above) before
rolling back past any of the three named here regardless.


## Medical reports storage (Phase 4)

The feature is OFF until `MEDICAL_REPORTS_ENABLED=true`. Uploaded files are encrypted and written to the private `reports` disk (`REPORTS_ROOT`, default `storage/app/private/reports`). A Dokku container is ephemeral: without a persistent mount every deploy deletes every report.

One-time setup on the Dokku host (app name `healthylife-api` as an example):

```
sudo mkdir -p /var/lib/dokku/data/storage/healthylife-api/reports
sudo chown -R 1000:1000 /var/lib/dokku/data/storage/healthylife-api   # the app user of the nixpacks image
dokku storage:mount healthylife-api /var/lib/dokku/data/storage/healthylife-api/reports:/app/storage/app/private/reports
dokku config:set healthylife-api MEDICAL_REPORTS_ENABLED=true
dokku ps:rebuild healthylife-api
```

Also:
- Body size: reports are up to 10 MB. Set `dokku nginx:set healthylife-api client-max-body-size 12m` (the default is 1m, which answers 413 before Laravel sees the file) and `dokku proxy:build-config healthylife-api`.
- Back up the mounted directory AND `APP_KEY`: the files are encrypted with it, so a backup without the key is unreadable and rotating the key makes existing files unreadable.
- Alternative: point `MEDICAL_REPORTS_DISK` at an S3-compatible disk instead of mounting (a private bucket, no public ACL).
- The daily job `reports:purge` (03:30 clinic time, in the schedule) removes files of reports a patient deleted more than 30 days ago; the Dokku cron entry already runs `schedule:run`.
- Verify after a deploy: upload a test report, run `dokku run healthylife-api ls storage/app/private/reports`, redeploy, and open the report again.
