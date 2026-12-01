#!/bin/sh
# Rendered accessibility sweep and keyboard walk (EA-5, A-01/A-02).
#
#   npm run build && sh tests/a11y/run.sh
#
# Builds two throwaway SQLite databases, serves each with `php artisan serve`, and runs tests/a11y/sweep.mjs (Playwright +
# axe-core, WCAG 2.2 A/AA) over the main guest, buyer, seller and operator pages at 1440, 768 and 390 px wide, in light and dark:
#
#   stocked  the R43 demo marketplace (emall:demo-seed): real stores, products, orders, a cart and a checkout
#   empty    the shop as it is live today: the category tree and nothing for sale (emall:seed-categories)
#
# Exits non-zero when any serious or critical violation is found. Your own database, .env and caches are never used:
# DB_* and the drivers are forced for this run only. APP_ENV=local with EMALL_DEV_ROUTES=true so the local-only
# /dev/login route exists (it signs in as the demo people); neither is ever set in production.
# Options (environment): A11Y_REPORT=path.json (full results), A11Y_SCREENSHOTS=dir (one full-page PNG per state),
# A11Y_WIDTHS=1440,768,390, A11Y_THEMES=light,dark, A11Y_ONLY=stocked|empty, A11Y_CMD (see the end).
set -eu
cd "$(dirname "$0")/../.."

if [ -f bootstrap/cache/config.php ]; then
    echo "A cached config (bootstrap/cache/config.php) would override this run's settings. Run: php artisan config:clear" >&2
    exit 2
fi
if [ ! -f public/build/manifest.json ]; then
    echo "No asset build. Run: npm run build" >&2
    exit 2
fi

WORK=$(mktemp -d)
PIDS=""
cleanup() {
    for pid in $PIDS; do kill "$pid" 2>/dev/null || true; done
    rm -rf "$WORK"
}
trap cleanup EXIT INT TERM

export APP_ENV=local EMALL_DEV_ROUTES=true APP_DEBUG=false
export DB_CONNECTION=sqlite DB_URL= DB_HOST= DB_PORT= DB_USERNAME= DB_PASSWORD=
# The cache is per request (array): the two servers share storage/, and a file cache let the empty shop show the stocked shop's category counts.
export SESSION_DRIVER=file CACHE_STORE=array QUEUE_CONNECTION=sync MAIL_MAILER=array BROADCAST_CONNECTION=log
export LOG_CHANNEL=stderr LOG_LEVEL=error FILESYSTEM_DISK=local
export EMALL_CHECKOUT_REQUIRES_GATEWAY=false EMALL_E2E_FAKE_PAYSTACK=false
export PAYSTACK_SECRET_KEY= PAYSTACK_PUBLIC_KEY= ANALYTICS_INGEST_URL= ANALYTICS_INGEST_SECRET= INFODOT_SERVICE_SECRET=
export PHP_CLI_SERVER_WORKERS=4

[ -e public/storage ] || php artisan storage:link >/dev/null

prepare() { # name, seed command
    db="$WORK/$1.sqlite"
    touch "$db"
    DB_DATABASE="$db" php artisan migrate --force >/dev/null
    DB_DATABASE="$db" php artisan $2 >/dev/null
}

serve() { # name, port
    DB_DATABASE="$WORK/$1.sqlite" APP_URL="http://127.0.0.1:$2" php artisan serve --host=127.0.0.1 --port="$2" >"$WORK/$1.log" 2>&1 &
    PIDS="$PIDS $!"
    i=0
    until curl -fs -o /dev/null "http://127.0.0.1:$2/up"; do
        i=$((i + 1))
        if [ "$i" -gt 60 ]; then echo "The $1 server did not start:" >&2; cat "$WORK/$1.log" >&2; exit 2; fi
        sleep 1
    done
}

ONLY=${A11Y_ONLY:-}
if [ "$ONLY" != "empty" ]; then prepare stocked emall:demo-seed; serve stocked 9311; export A11Y_STOCKED_URL=http://127.0.0.1:9311; fi
if [ "$ONLY" != "stocked" ]; then prepare empty emall:seed-categories; serve empty 9312; export A11Y_EMPTY_URL=http://127.0.0.1:9312; fi

# The axe sweep, then the keyboard walk of cart and checkout (tests/a11y/keyboard-checkout.mjs); both always run, either failing fails.
# A11Y_CMD runs something else against the same two servers instead.
if [ -n "${A11Y_CMD:-}" ]; then sh -c "$A11Y_CMD"; exit $?; fi
status=0
node tests/a11y/sweep.mjs || status=1
node tests/a11y/keyboard-checkout.mjs || status=1
exit $status
