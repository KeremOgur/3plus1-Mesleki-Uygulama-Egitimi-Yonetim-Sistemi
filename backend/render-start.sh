#!/bin/sh
set -eu
cd /app/backend
: "${DB_URL:?Missing Render Postgres URL}" "${MUE_APP_SECRET:?Missing application secret}"
export APP_ENV=production APP_DEBUG=false APP_LOCALE=tr APP_FALLBACK_LOCALE=tr
export APP_URL="${RENDER_EXTERNAL_URL:?Missing Render URL}"
[ "$APP_URL" = "https://mueproject.onrender.com" ] || exit 1
: "${PRESENTATION_VERIFIER:?Missing demo credentials}"
export APP_ENV=presentation MUE_SCHEMA=mue_sunum11 SESSION_COOKIE=mue_sunum11_session
export APP_KEY="$(php -r 'echo "base64:", base64_encode(hash("sha256", getenv("MUE_APP_SECRET"), true));')"
unset MUE_APP_SECRET
export DB_CONNECTION=pgsql SESSION_DRIVER=database SESSION_ENCRYPT=true SESSION_SECURE_COOKIE=true
export CACHE_STORE=database QUEUE_CONNECTION=database LOG_CHANNEL=stderr
export MATCHING_PYTHON=/app/optimizer/.venv/bin/python MATCHING_RUNNER=/app/optimizer/runner.py
export OPENBLAS_NUM_THREADS=1 OMP_NUM_THREADS=1
php -r '
require "vendor/autoload.php";
$app=require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db=$app->make("db")->connection();
$db->statement("CREATE SCHEMA IF NOT EXISTS mue_sunum11");
if ($db->scalar("SELECT current_schema()") !== "mue_sunum11") exit(1);
'
php artisan migrate --force --no-interaction
# Resolve pgcrypto without adding the old application's tables to search_path.
php -r '
require "vendor/autoload.php";
$app=require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app->make("db")->connection()->statement("CREATE OR REPLACE FUNCTION mue_sunum11.digest(text,text) RETURNS bytea LANGUAGE SQL IMMUTABLE STRICT PARALLEL SAFE RETURN public.digest(\$1,\$2)");
'
php artisan db:seed --class=PresentationSeeder --force --no-interaction
unset PRESENTATION_VERIFIER
php artisan config:cache
php artisan schedule:work &
scheduler=$!
php artisan queue:work --sleep=3 --timeout=150 --tries=2 &
worker=$!
php artisan serve --host=0.0.0.0 --port="${PORT:-10000}" --no-reload &
web=$!
trap 'kill "$scheduler" "$worker" "$web" 2>/dev/null || true; exit 0' TERM INT
while kill -0 "$scheduler" && kill -0 "$worker" && kill -0 "$web"; do sleep 5; done
exit 1
