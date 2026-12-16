# Production configuration

Phase 14 (3 October 2026), extended in the production readiness closure. This is the checklist an
operator works through before a HumIQ environment serves real employees.

- **`php artisan humiq:config:validate [--as-production] [--json]`** (closure) checks the
  configuration. Each finding has a key, a category (missing / insecure / invalid / incompatible /
  advisory) and a rule, **never a value**. The command exits non-zero on any error. In production the
  same validator makes `/health/ready` return 503 while an error remains.
- **`php artisan humiq:readiness`** combines the validator with runtime health, audit chains, the
  statutory gate and operator evidence. The **Platform readiness** page shows the same report.
- **In production `APP_DEBUG=true` is ignored at boot** (forced off and logged critical); the validator
  still reports it so it gets fixed.

> Software readiness is not production readiness. Passing every check below means the environment
> is *configured*. Statutory payroll stays **BLOCKED** until rules are verified with authoritative
> evidence (see `docs/architecture/statutory-production-readiness.md`). Backups and disaster recovery
> stay unverified until restored in the target environment (see `backup-and-disaster-recovery.md`).

## 1. Application

| Setting | Required value | Checked by readiness |
|---|---|---|
| `APP_ENV` | `production` | yes (FAIL otherwise) |
| `APP_DEBUG` | `false` | yes (FAIL) |
| `APP_KEY` | set, 32-byte base64; kept in the secret store, never in git | yes (FAIL if missing) |
| `APP_PREVIOUS_KEYS` | set only during a key rotation | — |
| `APP_URL` | the public `https://` URL (used for signed links and webhook / AI proposal host checks) | yes (WARN if not https) |
| `LOG_LEVEL` | `info` or `warning` (never `debug`) | yes (WARN) |
| `LOG_CHANNEL` / `LOG_STACK` | `stack` → `daily` or `stderr` (all carry the redaction tap) | yes (FAIL if a channel without the tap) |

## 2. Database

| Setting | Required value | Checked |
|---|---|---|
| `DB_CONNECTION` | `mysql` (8.0+; InnoDB, REPEATABLE READ: the concurrency guarantees were proven on MySQL) | yes (WARN for others) |
| `DB_DATABASE` | a dedicated schema; never shared with another application | — |
| User grants | DML + DDL for migrations only from the deploy role; the runtime user needs no `DROP` | — |
| TLS | `MYSQL_ATTR_SSL_CA` set when the database is remote | — |
| Backups | see the backup / DR runbook | readiness reports "not verified" |

## 3. Cache, session, queue

| Setting | Required value | Checked |
|---|---|---|
| `CACHE_STORE` | `redis` or `database`. Never `array` or `file` on more than one node: scheduler locks (`onOneServer`) and the heartbeat need a shared store | yes (FAIL for array) |
| `SESSION_DRIVER` | `redis` or `database` | yes (WARN for file / array) |
| `SESSION_SECURE_COOKIE` | `true` | yes (WARN) |
| `SESSION_ENCRYPT` | `true` recommended | — |
| `QUEUE_CONNECTION` | `redis` or `database`, **never `sync`** in production | yes (FAIL for sync) |
| `DB_QUEUE_RETRY_AFTER` / `REDIS_QUEUE_RETRY_AFTER` | ≥ 3900 (above the longest job timeout) | yes (FAIL) |
| Workers | supervised `queue:work --timeout=3700` (or Horizon), restarted on deploy | heartbeat / failed jobs via `/health/ready` |
| Scheduler | cron `* * * * * php artisan schedule:run` on one node | heartbeat age |

### 3d. Queue worker (owner, 2026-12-16)

Production must run a queue worker at all times. Without one, mail, notifications, master uploads and the recalculation
of attendance days wait in the `jobs` table. On 2026-12-16 a monthly attendance upload was imported, but the calendar
kept showing the days as absent. The web server now works out an upload's days itself when no worker has reported in
the last three minutes (`QueueHeartbeat`). Everything else still needs the worker. `deploy.sh` warns when none is
running.

A systemd unit, `/etc/systemd/system/humiq-queue.service`. Set `User` to the account PHP-FPM runs as (www-data,
apache or nginx) and the paths to this server's:

```ini
[Unit]
Description=HumIQ queue worker
After=network.target mariadb.service mysql.service

[Service]
User=www-data
Group=www-data
WorkingDirectory=/var/www/hcms
ExecStart=/usr/bin/php artisan queue:work --sleep=3 --tries=3 --timeout=3700 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

Then `sudo systemctl daemon-reload && sudo systemctl enable --now humiq-queue`. `--max-time` restarts the worker every
hour, and `Restart=always` brings it back. `php artisan queue:restart` in deploy.sh makes it load each release.
To run waiting jobs once by hand: `php artisan queue:work --stop-when-empty`.

### 3c. Employment data requirements (R2, remediation I.13)

| Setting | Default | Notes |
|---|---|---|
| `HUMIQ_SEED_EMPLOYMENT_REQUIREMENTS` | `true` | OD-4: a new organisation starts with Location, Department, Designation and Employment type required on Warn. Existing organisations are never given a policy. |
| `HUMIQ_PREFLIGHT_QUEUE_THRESHOLD` | `30000` | Employed people above which the pre-flight runs on the queue instead of in the page request (about 0.6 s per 1,000 people on MySQL 8.4). |
| `HUMIQ_PREFLIGHT_QUEUE` | `default` | The queue `RunEmploymentRequirementsPreflight` goes to: a worker must listen on it. |
| `HUMIQ_PREFLIGHT_EVIDENCE_HOURS` | `24` | How long a completed queued pre-flight counts as evidence for "Switch to Block" (never past the 30-day validity of the pre-flight record). |

## 3a. Proxies and HTTPS (closure)

| Setting | Required value | Checked |
|---|---|---|
| `HUMIQ_TRUSTED_PROXIES` | The load balancer / TLS terminator addresses or CIDRs (comma-separated), or `*` only when nothing but the proxy can reach the app. `X-Forwarded-*` headers are trusted only from these | advisory when empty |
| HSTS | At the proxy | — |

Without trusted proxies, a TLS-terminating load balancer makes the app see plain http. Secure cookies,
https URLs and signed links then break, and clients could not be told apart by IP.

## 3b. Redis (closure)

Redis is optional. The `database` store and queue are valid shared backends. When any of cache, queue
or session uses Redis:

- the `redis` PHP extension is loaded (`REDIS_CLIENT=phpredis`), or `predis/predis` is installed;
- `REDIS_HOST` and `REDIS_PASSWORD` are set;
- `/health/ready` pings Redis (critical).

The cache store must support atomic locks, since scheduler `onOneServer` / `withoutOverlapping`
depend on them. `/health/ready` exercises a lock (`locks` check). **Not verified here:** no Redis
server or extension exists on the build workstation.

## 4. Storage

| Setting | Required value | Checked |
|---|---|---|
| `HUMIQ_DOCUMENTS_DISK` | a private disk. `local` is acceptable on one node with backed-up storage; multi-node deployments need shared object storage (S3-compatible) | yes (probe write / read / delete) |
| `filesystems.disks.local.serve` | `false` (Phase 14: files are served only through authorised, audited routes) | yes (FAIL) |
| S3 (closure) | The `league/flysystem-aws-s3-v3` adapter **is installed**; the `s3` disk is private and throws on failure. Configure `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET` (`AWS_ENDPOINT` / `AWS_USE_PATH_STYLE_ENDPOINT` for S3-compatible stores) for a bucket with Block Public Access, default encryption and versioning | yes (missing credentials, adapter) |
| Storage roles (closure) | `HUMIQ_DOCUMENTS_DISK`, `HUMIQ_STAGING_DISK` (form uploads), `HUMIQ_COMPLIANCE_DISK` (statutory evidence and returns), `HUMIQ_WAREHOUSE_DISK`, `FILESYSTEM_DISK` (Livewire temporary uploads). On more than one node, set all to `s3` and `HUMIQ_SHARED_STORAGE_REQUIRED=true` | yes (every role) |
| Moving existing files | Changing a role's disk does not move files already stored; copy them first (paths are unchanged, under `tenants/{id}/…`) | — |
| `HUMIQ_WAREHOUSE_DISK` | private; the feed carries non-sensitive fields unless a tenant enables `warehouse.include_sensitive` | — |

## 5. Mail and notifications

| Setting | Required value | Checked |
|---|---|---|
| `MAIL_MAILER` | a real transport (`smtp`, `postmark`, `ses`, `resend`), not `log` or `array` | yes (WARN) |
| `MAIL_FROM_ADDRESS` | a monitored address on the tenant-facing domain | yes (WARN if the default) |
| SMS / WhatsApp / push | still the log placeholder driver; real providers are Integration Hub work (deferred) | — |

## 6. Security

| Setting | Required value | Checked |
|---|---|---|
| HTTPS | enforced at the proxy; HSTS | — |
| Trusted proxies | configured for the load balancer | — |
| `HUMIQ_HEALTH_TOKEN` | set (≥ 24 random characters). Without it `/health/ready` shows statuses only. Monitoring sends it as `X-Health-Token` | yes |
| Outbound SSRF guard (closure) | `HUMIQ_OUTBOUND_ALLOW_HTTP=false`; `HUMIQ_OUTBOUND_ALLOWED_PORTS` (default 443,80,8443,8080); `HUMIQ_OUTBOUND_ALLOWED_HOSTS` empty unless an on-premises receiver is approved | yes |
| BGV callback (closure) | Each provider gets an Integration Hub system of kind `bgv` bound to its own API key; the provider signs every callback | — |
| `HUMIQ_ENFORCE_VERIFIED_RULES` | leave unset or `true`. Production enforces verified statutory rules whatever this says | — |
| Tenant security policy | MFA, IP allow-list and idle timeout per tenant (Security policy page) | — |
| API keys | issued per integration with the minimum scopes; expiry dates set | — |
| Secrets | `APP_KEY`, DB / Redis / mail / AWS credentials, `ANTHROPIC_API_KEY` and integration secrets live in the secret store; **never committed** | the repository holds only `.env.example` |
| `HUMIQ_HSTS_MAX_AGE` (SaaS.11) | at least 31536000 (one year) | yes (error below a year) |
| `HUMIQ_ROBOTS_TAG` (SaaS.11) | leave the default `noindex, nofollow`: every response carries it, and `robots.txt` disallows everything. HumIQ is a private platform, and invitation and signup links carry their token in the path | warning when empty |
| `HUMIQ_SEED_PASSWORD` (SaaS.11) | **unset**. It exists only for local demo seeding | yes (error when set) |
| Platform operators' MFA (SaaS.11) | every operator who can sign in has an authenticator enrolled **before** production. An operator without one is asked to enrol at the next sign-in, so a leaked password alone would let someone else enrol theirs | readiness (FAIL in production) |
| No demo or test accounts (SaaS.13) | no account that can sign in uses a reserved, undeliverable domain (`.local`, `.test`, `example.*`); every seeded, showcase and factory account does | readiness (FAIL in production) |

### 6a. Release switches (SaaS.11)

Each switch that releases a gated capability is refused in production unless the owner's written authorisation is
recorded beside it. The reference is an identifier of that decision (for example a ticket or minute number), **not a
secret and not a credential**. The validator checks only that it is present. Whether the authorisation is genuine is
checked by the people who review the deployment.

| Switch | Authorisation reference | Rule in production |
|---|---|---|
| `HUMIQ_PUBLIC_SIGNUP_ENABLED` | `HUMIQ_PUBLIC_SIGNUP_AUTHORISATION` | error when on without a reference (D10-1) |
| `HUMIQ_TENANT_DELETION_ENABLED` | `HUMIQ_TENANT_DELETION_AUTHORISATION` | error when on without a reference (D-8, F11) |
| `HUMIQ_RAZORPAY_ENABLED` | none: live payments are not released | error when on |
| `HUMIQ_RAZORPAY_KEY_ID` | none | error for a live key (`rzp_live_…`) |
| `HUMIQ_TENANT_DELETION_ENABLED` also needs `HUMIQ_DELETION_REGISTER_DISK` (SaaS.12) | a configured filesystem disk, private, versioned and backed up separately from the database | error when deletion is on without it, or when the disk does not exist |

### 6b. Files (SaaS.12)

| Check | Rule in production |
|---|---|
| `.env` permissions (`ENV_FILE_PERMISSIONS`) | error when other system accounts can read or write it (use 640 or 600, owned by the deploy user). Nothing is checked when secrets arrive as environment variables with no file |
| `storage/` and `bootstrap/cache` (`STORAGE_PERMISSIONS`) | error when the application user cannot write them |

## 7. AI

| Setting | Required value | Checked |
|---|---|---|
| `HUMIQ_AI_PROVIDER` | `none` (deterministic answers only) unless the organisation approved an external provider | yes (WARN when external is on and a tenant's data policy is `restricted`) |
| `ANTHROPIC_API_KEY` | only when the provider is `anthropic` | — |
| Tenant `ai.external_data_policy` | `allowed` (default) or `none`; `restricted` only with a documented decision | per tenant |
| `HUMIQ_AI_RATE_LIMIT` | 20 per user per minute (default) | — |

## 8. Observability

| Item | Requirement |
|---|---|
| `/health/live` | wire as the liveness probe (no dependencies) |
| `/health/ready` | wire as the readiness probe; alert on `down` (503) and on `degraded` lasting more than 10 minutes |
| `HUMIQ_SLOW_QUERY_MS` | 1000 (default); review `Slow query` log lines weekly |
| Failed jobs | alert on any `Queue job failed` line or a non-zero `failed_jobs` count |
| Dead letters | alert on `integrations` warnings (inbound or webhook dead letters) |
| Audit chain | run `php artisan humiq:audit:verify` daily and alert on a broken chain |

## 9. Deploy sequence

`./deploy.sh` (repository root, run on the server after every merge into `main`) runs these steps in order. It asks
for step 2 rather than taking the backup itself, and reports step 8 without keeping the application down.

git carries source only. A `git pull` without steps 3 and 6 leaves production on the old compiled theme (`public/build`
is gitignored) and on stale route, config and Filament component caches, so redesigned screens look different from
local and newer pages are missing.

1. `php artisan down` (or blue/green).
2. Back up the database (see the backup runbook). **Do not proceed without a fresh backup.**
3. `composer install --no-dev --optimize-autoloader`, then `npm ci --include=dev --ignore-scripts && npm run build`
   - The build writes `public/build`: the Filament theme (`resources/css/filament/admin/theme.css`, every `.pos-*`
     component, the attendance and leave calendars) and `resources/js/humiq.js`. It needs Node 20.19+ or 22.12+.
4. `php artisan migrate --force --isolated` (migrations are additive. Each Phase 14 `down()` was replayed twice on a disposable database; see the Phase 14 report).
   - `--isolated` takes a cache lock, so a second server running the same step waits and does nothing (SaaS.12, tested).
   - It needs the cache store to exist: on a **first install** with the database cache store, run without `--isolated`, from one server only.
   - **An interrupted migration does not recover by re-running.** MySQL DDL is not transactional: a run killed part-way
     leaves a half-applied migration, and the re-run fails with "table already exists" (SaaS.12, tested). Recover by
     restoring the step 2 backup (or by a reviewed manual repair), never by editing the `migrations` table blindly.
5. `php artisan db:seed --force` (the production baseline, `ProductionSeeder`; idempotent, run it on every deploy)
   - Runs `humiq:sync-permissions`:
     - adds new permission keys to the catalogue;
     - gives each tenant's system roles only the permissions this release introduced to their templates, recorded as
       `ROLE_CHANGED` with no actor;
     - a permission a tenant removed from a system role stays removed (SaaS.12); custom roles, role assignments and
       passwords are never touched.
   - Runs `humiq:compliance:sync`: statutory rule packs, regulatory notices and export layouts (insert-only; never VERIFIED).
   - Creates the first platform operator once, when `HUMIQ_BOOTSTRAP_OPERATOR_EMAIL` is set (§9a).
   - Provisions the first tenant once, when `HUMIQ_BOOTSTRAP_TENANT_NAME` is set (§9a).
   - In production it seeds nothing else: no demo data, no password. The showcase seeders still refuse production.
     A demo organisation is a separate, deliberate step (§9b, `./deploy.sh --demo`).
   - `php artisan humiq:sync-permissions` alone remains a valid step 5 on an upgrade.
6. `php artisan optimize:clear --except=cache && php artisan optimize`
   - Rebuilds the config, route, event and view caches plus Filament's component cache (`filament:optimize`) and the
     icon cache. A stale Filament component cache hides every page and resource added since it was built.
   - `--except=cache` keeps the application cache (scheduler locks, heartbeat).
7. `php artisan queue:restart`, then reload the website's PHP (`systemctl reload php8.x-fpm`, or the web server for
   mod_php). PHP's opcode cache keeps the previous release's code until then: on 2026-12-16 a deploy left production
   on the old screens. deploy.sh reloads every running php-fpm / Apache service (as root or with passwordless sudo) and
   says so when it cannot.
8. `php artisan humiq:readiness`: no FAIL lines.
9. `php artisan up`.
10. Live check: deploy.sh stamps each release (`storage/app/release`: commit and time, read into the cached config as
    `humiq.release`), and `/up` answers with a fingerprint of it in the `X-HumIQ-Release` header (a hash, never the
    commit). After `up` the script compares the two and prints a WARNING when the website still serves an older
    release. By hand: `curl -sI https://<host>/up | grep -i x-humiq-release`.

### 9a. Production baseline seed (`ProductionSeeder`)

`php artisan db:seed --force` runs `DatabaseSeeder`, which in production runs only `ProductionSeeder`. Each part can
also run alone, for example `php artisan db:seed --class=Database\\Seeders\\Production\\PlatformOperatorSeeder --force`.
Every part is idempotent: a second run changes nothing and sends nothing.

| Seeder | What it creates | Configured by |
|---|---|---|
| `PermissionCatalogueSeeder` | Permission catalogue; system roles of every tenant topped up (`humiq:sync-permissions`) | `config/humiq.php` |
| `StatutoryPackSeeder` | Statutory rule versions, notices, export layouts (`humiq:compliance:sync`) | `database/data/compliance` |
| `PlatformOperatorSeeder` | The first platform operator. It is created once, never changed, and **no password** is set or shown. The operator is e-mailed a password-reset link (or uses "Forgot password") and enrols MFA at the first sign-in | `HUMIQ_BOOTSTRAP_OPERATOR_EMAIL`, `HUMIQ_BOOTSTRAP_OPERATOR_NAME` |
| `FirstTenantSeeder` | The first tenant, provisioned once like the Tenants page does it: system roles, defaults, and an invited Tenant Super Admin. No plan or price is assigned | `HUMIQ_BOOTSTRAP_TENANT_NAME`, `_SLUG`, `_COUNTRY`, `_TIMEZONE`, `_CURRENCY`, `_ADMIN_NAME`, `_ADMIN_EMAIL` |

Leave a bootstrap variable empty to skip that part. The seeder stops with an error, and changes nothing, when:
- an address uses a reserved, undeliverable domain (`.local`, `.test`, `example.*`; production only);
- the operator address belongs to a tenant user (a tenant account is never promoted);
- the tenant slug is reserved or malformed;
- the tenant administrator's address is already in use.

The values are not secrets. Once the operator and the tenant exist, they may stay set: a later run leaves both unchanged.

**Deliberately not seeded.** Each of these is an owner decision, or needs a second operator's approval, and is entered
on the platform pages:
- plans and prices (D-1, B-4);
- billing markets, the selling entity and invoice series (B-7);
- commercial policies;
- loading and verifying the billing statutory dataset;
- verifying statutory rules;
- retention policies (D-8);
- demo data (§9b: a separate seeder, never run by `db:seed`).

The seeder prints these remaining steps at the end of its run.

### 9b. Demo organisation (`DemoOrganisationSeeder`)

To show HumIQ working on a server, a fictional tenant, **Demo Group** (address `demo`), is filled through the domain
services: organisation, two dozen people, attendance, leave, payroll, performance, learning, assets, help desk,
knowledge, announcements, exits, expenses, recognition and notifications. It runs only when asked:

```bash
php artisan db:seed --class='Database\Seeders\Demo\DemoOrganisationSeeder' --force   # or ./deploy.sh --demo
```

- Idempotent: safe on every deploy; records people changed in the demo stay as they are until the nightly reset.
- Every account is on `demo.local` and shares `HUMIQ_DEMO_PASSWORD` (12+ characters; unset, each run generates one
  and prints it). Each run sets every demo account to that password, so changing the value rotates them.
- Production never mails a reserved, undeliverable domain (`SuppressUndeliverableMail`), so nothing bounces.
- `humiq:readiness` keeps the FAIL line "No demo or test sign-in accounts" while the demo can sign in, on purpose.
- It refuses a tenant at the address `demo` that it did not create (`metadata.demo_organisation`).
- It creates no platform operator.
- **Shared sign-ins (2026-12-02).** The demo's `demo.local` accounts cannot have their password, e-mail address or
  authenticator changed, or be deleted (`HUMIQ_DEMO_LOCK_ACCOUNTS`, default on). They are never sent to set up an
  authenticator or replace an expired password. Only the demo seeders and the reset change them
  (`App\Domain\Platform\Support\DemoOrganisation`).
- **Nightly reset (2026-12-02).** `humiq:demo:reset` empties the tenant and builds it again every night at 03:00 India
  time (`HUMIQ_DEMO_NIGHTLY_RESET`, unset = production only; `HUMIQ_DEMO_RESET_AT`, `HUMIQ_DEMO_RESET_TIMEZONE`). It
  uses the tenant-deletion inventory, keeps the tenant row and Markedge's records, and needs `HUMIQ_DEMO_PASSWORD`. It
  refuses an unmarked, closed or held tenant, and it stops before deleting anything a kept record still references.

Sign-ins, the reset and the full command list: [deploy-commands.md](deploy-commands.md) §3.
