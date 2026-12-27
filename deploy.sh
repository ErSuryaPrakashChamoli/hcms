#!/usr/bin/env bash
# Production deploy (docs/operations/production-configuration.md §9). Run it on the server, from the application root,
# after every merge into main.
#
# git carries only source code. public/build (the compiled theme: calendars, Home, launcher, every .pos-* screen),
# vendor/, node_modules/ and the caches in bootstrap/cache are built here, so a `git pull` alone leaves production
# showing the old screens, and pages added since the last `php artisan optimize` stay missing.
#
# Usage: ./deploy.sh [branch, default main] [--yes] [--demo]
#   --yes   skip the backup question (only when a fresh database backup was taken: §9 step 2)
#   --demo  also create or top up the fictional demo organisation "Demo Group" (§9b): DemoOrganisationSeeder, after the
#           caches are rebuilt so it reads the current .env (HUMIQ_DEMO_PASSWORD). Safe on every deploy.
# On a failure after maintenance mode is on, the application stays down: fix the cause and run the script again.
#
# WEB_USER / WEB_GROUP name the account PHP runs as for the website (default: found from the running PHP-FPM, Apache
# or nginx workers, else www-data). storage/ and bootstrap/cache are handed to it at the end, because the artisan
# commands here (and the demo seeder) create folders as the account running this script, closed to the web server:
# 2026-11-30, uploads failed with "Unable to create a directory at storage/app/private/tenants/2/imports".
set -euo pipefail
cd "$(dirname "$0")"

BRANCH=main
CONFIRMED=0
DEMO=0
for arg in "$@"; do
  case "$arg" in
    --yes) CONFIRMED=1 ;;
    --demo) DEMO=1 ;;
    -*) echo "Unknown option: $arg" >&2; exit 2 ;;
    *) BRANCH="$arg" ;;
  esac
done

step() { printf '\n==> %s\n' "$*"; }

# The website's account: named, else the first PHP-FPM / Apache / nginx worker not running as root, else www-data.
web_user() {
  if [ -n "${WEB_USER:-}" ]; then echo "$WEB_USER"; return; fi
  local found
  for name in php-fpm apache2 httpd nginx; do
    found=$(ps -eo user=,comm= 2> /dev/null | awk -v n="$name" 'index($2, n) == 1 && $1 != "root" { print $1; exit }')
    [ -n "$found" ] && { echo "$found"; return; }
  done
  echo www-data
}

# Nothing is touched until these pass.
[ -f .env ] || { echo "No .env here: run this from the application root on the server." >&2; exit 2; }
if ! git diff --quiet || ! git diff --cached --quiet; then
  echo "The server has edits to tracked files. Make the change in the repository and merge it; discard these first:" >&2
  git status --short --untracked-files=no >&2
  exit 2
fi
command -v node > /dev/null && command -v npm > /dev/null ||
  { echo "Node.js and npm are needed to build public/build (Node 20.19+ or 22.12+)." >&2; exit 2; }
node -e 'const [a, b] = process.versions.node.split(".").map(Number); process.exit((a === 20 && b >= 19) || (a === 22 && b >= 12) || a >= 23 ? 0 : 1)' ||
  { echo "Node.js $(node -v) is too old for Vite 8: install 20.19+ or 22.12+." >&2; exit 2; }
if [ "$CONFIRMED" -ne 1 ]; then
  read -r -p "Fresh database backup taken (§9 step 2)? [y/N] " answer
  [[ "$answer" =~ ^[Yy]$ ]] || { echo "Stopped: take the backup first." >&2; exit 2; }
fi

step "Fetching origin/$BRANCH"
git fetch origin "$BRANCH"
if git rev-parse --verify --quiet "refs/heads/$BRANCH" > /dev/null &&
  ! git merge-base --is-ancestor "$BRANCH" "origin/$BRANCH"; then
  echo "The server's $BRANCH has commits that origin/$BRANCH does not: merge them in the repository first." >&2
  exit 2
fi

step "Maintenance mode"
php artisan down --retry=60
trap 'echo >&2; echo "DEPLOY FAILED at the step above. The application is still in maintenance mode." >&2; echo "Fix the cause and run ./deploy.sh again; run php artisan up only once code, assets and database match." >&2' ERR

step "Code: $BRANCH at origin/$BRANCH"
git checkout "$BRANCH"
git merge --ff-only "origin/$BRANCH"
git log -1 --format='%h %s (%cr)'
# Owner, 2026-12-16: this release's stamp (commit and time), read into the cached configuration; /up answers with its
# fingerprint and the live check at the end compares it (2026-12-16: a deploy left the website on the old screens).
RELEASE="$(git rev-parse --short HEAD) $(date -u +%Y%m%dT%H%M%SZ)"
printf '%s\n' "$RELEASE" > storage/app/release

step "Settings: this release's names in .env, and no settings cached by the last release"
# The cached config holds the last release's settings, which the commands below would read in place of this release's
# config files (on 2026-11-30 every key was renamed: config('humiq.…') read through the old cache finds nothing).
rm -f bootstrap/cache/config.php
# 2026-11-30 the product was renamed HumIQ (from PeopleOS): its settings are HUMIQ_… and APP_NAME / MAIL_FROM_NAME say
# HumIQ. Done on the first deploy after the rename, with the old file kept as .env.before-humiq; afterwards nothing matches.
if grep -qE '^PEOPLEOS_|^(APP_NAME|MAIL_FROM_NAME)=.*PeopleOS' .env; then
  cp -p .env .env.before-humiq
  sed -i -E -e 's/^PEOPLEOS_/HUMIQ_/' -e '/^(APP_NAME|MAIL_FROM_NAME)=/s/PeopleOS/HumIQ/g' .env
  echo "Renamed the settings in .env to HUMIQ_… (the file before: .env.before-humiq)."
fi
old_name_keys=$( (grep -iE '^[A-Za-z0-9_]+=.*peopleos' .env || true) | cut -d= -f1 | tr '\n' ' ')
[ -z "$old_name_keys" ] || echo "Review these .env settings: their values still mention PeopleOS: $old_name_keys" >&2

step "PHP dependencies (also publishes Filament's own assets)"
composer install --no-dev --optimize-autoloader --no-interaction

step "Front-end build: public/build"
npm ci --include=dev --ignore-scripts --no-audit --no-fund
npm run build

step "Database: migrations, then the production baseline (permissions, statutory packs)"
php artisan migrate --force --isolated
php artisan db:seed --force

step "Caches: clear the stale ones, rebuild config, routes, events, views, Filament components and icons"
php artisan optimize:clear --except=cache
php artisan optimize
php artisan queue:restart
# The live line for messages and calls, where it runs (docs/operations/chat-and-calls.md): loads this release.
php artisan reverb:restart || true

step "PHP: reload the website's PHP, so it serves this release (its opcode cache keeps the old code until then)"
reloaded=""
for unit in $(systemctl list-units --type=service --state=running --no-legend --plain 2> /dev/null |
  awk '{ print $1 }' | grep -E '^(php[0-9.]*-fpm|php-fpm|apache2|httpd|lsws|lshttpd)\.service$' || true); do
  if [ "$(id -u)" -eq 0 ]; then
    systemctl reload "$unit" && reloaded="$reloaded $unit"
  elif sudo -n true 2> /dev/null; then
    sudo systemctl reload "$unit" && reloaded="$reloaded $unit"
  fi
done
if [ -n "$reloaded" ]; then
  echo "Reloaded:$reloaded"
else
  echo "PHP was not reloaded here (no running php-fpm / Apache service found, or no sudo)." >&2
  echo "Reload it yourself, e.g. sudo systemctl reload php8.3-fpm (or restart the web server); the live check below tells." >&2
fi

step "Salary uploads left in draft: submitted for review, as their uploader"
# Reported, never keeps the application down. Uploads run before 2026-12-07 stayed drafts nobody else could approve.
php artisan humiq:compensation:submit-draft-uploads ||
  echo "Some salary uploads were not submitted (see above); the uploader can submit them from the cycle." >&2

if [ "$DEMO" -eq 1 ]; then
  step "Demo organisation (fictional data, demo.local sign-ins)"
  # Reported, never keeps the application down: the real tenants do not depend on the demo.
  php artisan db:seed --class='Database\Seeders\Demo\DemoOrganisationSeeder' --force ||
    echo "The demo organisation step failed (see above); the deploy itself is complete. Fix and rerun that command." >&2
fi

WEB_USER=$(web_user)
WEB_GROUP=${WEB_GROUP:-$(id -gn "$WEB_USER" 2> /dev/null || echo "$WEB_USER")}
step "Storage: owned by the website's account ($WEB_USER:$WEB_GROUP), so uploads can create their folders"
mkdir -p storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions \
  storage/framework/views storage/logs bootstrap/cache
if ! id "$WEB_USER" > /dev/null 2>&1; then
  echo "No system account '$WEB_USER': rerun with WEB_USER=<the account PHP runs as> ./deploy.sh --yes" >&2
elif [ "$(id -u)" -eq 0 ]; then
  chown -R "$WEB_USER:$WEB_GROUP" storage bootstrap/cache
  chmod -R u+rwX storage bootstrap/cache
elif sudo -n true 2> /dev/null; then
  sudo chown -R "$WEB_USER:$WEB_GROUP" storage bootstrap/cache
  sudo chmod -R u+rwX storage bootstrap/cache
fi
# Reported, never keeps the application down; uploads into these folders fail until it is fixed.
others=$(find storage bootstrap/cache ! -user "$WEB_USER" -print 2> /dev/null | head -n 5 || true)
if [ -n "$others" ]; then
  echo "These belong to another account than $WEB_USER, so the website cannot write into them (uploads fail):" >&2
  echo "$others" >&2
  echo "Fix as root: sudo chown -R $WEB_USER:$WEB_GROUP storage bootstrap/cache && sudo chmod -R u+rwX storage bootstrap/cache" >&2
fi

step "Readiness (reported, does not keep the application down)"
php artisan humiq:readiness || echo "Readiness reported FAIL lines above: review them (§9 step 8)." >&2

trap - ERR
step "Back online"
php artisan up

step "Background worker: queued work runs"
# Owner, 2026-12-16: production ran no queue worker, so queued work waited for ever (attendance days an upload marked
# kept showing absent until the web-server fallback). Reported, never fails the deploy.
if pgrep -f "artisan (queue:work|horizon)" > /dev/null 2>&1; then
  echo "OK: a queue worker is running ($(pgrep -fc "artisan (queue:work|horizon)") process(es)); queue:restart above has it load this release."
else
  echo >&2
  echo "WARNING: no queue worker is running. Mail, notifications, attendance recalculation and master uploads wait for one." >&2
  echo "Run one under systemd or supervisor (docs/operations/production-configuration.md §3d), e.g.:" >&2
  echo "  sudo systemctl enable --now humiq-queue" >&2
  echo "Until then, run what is waiting: php artisan queue:work --stop-when-empty" >&2
fi

step "Live check: the website serves this release"
# Reported, never fails the deploy: the website answers /up with the fingerprint of the release its PHP has loaded.
APP_URL=$(grep -E '^APP_URL=' .env | tail -n 1 | cut -d= -f2- | tr -d "\"'" || true)
expected=$(printf '%s' "$RELEASE" | sha1sum | cut -c1-12)
served=""
if [ -n "$APP_URL" ] && command -v curl > /dev/null 2>&1; then
  served=$(curl -sS -o /dev/null -D - --max-time 20 "${APP_URL%/}/up" 2> /dev/null |
    awk -F': *' 'tolower($1) == "x-humiq-release" { print $2 }' | tr -d '\r' || true)
fi
if [ "$served" = "$expected" ]; then
  echo "OK: ${APP_URL%/} serves release $RELEASE."
elif [ -z "$APP_URL" ] || ! command -v curl > /dev/null 2>&1; then
  echo "Not checked (no APP_URL in .env or no curl). Open ${APP_URL:-the site}/up and compare its X-HumIQ-Release header with $expected." >&2
else
  echo >&2
  echo "WARNING: ${APP_URL%/} does NOT serve this release yet (it answered '${served:-no release}', expected $expected)." >&2
  echo "The website's PHP still holds the previous code, so the screens stay as they were." >&2
  echo "Reload PHP (sudo systemctl reload php8.3-fpm, or restart the web server), then rerun: curl -sI ${APP_URL%/}/up" >&2
fi
