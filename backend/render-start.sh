#!/bin/sh
set -eu
cd /app/backend
: "${DB_URL:?Missing Render Postgres URL}" "${MUE_APP_SECRET:?Missing application secret}"
export APP_ENV=production APP_DEBUG=false APP_LOCALE=tr APP_FALLBACK_LOCALE=tr
export APP_URL="${RENDER_EXTERNAL_URL:?Missing Render URL}"
if [ "$APP_URL" = "https://mueproject.onrender.com" ] && [ -n "${PRESENTATION_VERIFIER:-}" ]; then
    export APP_ENV=presentation
fi
export APP_KEY="$(php -r 'echo "base64:", base64_encode(hash("sha256", getenv("MUE_APP_SECRET"), true));')"
unset MUE_APP_SECRET
export DB_CONNECTION=pgsql SESSION_DRIVER=database SESSION_ENCRYPT=true SESSION_SECURE_COOKIE=true
export CACHE_STORE=database QUEUE_CONNECTION=database LOG_CHANNEL=stderr
export MATCHING_PYTHON=/app/optimizer/.venv/bin/python MATCHING_RUNNER=/app/optimizer/runner.py
export OPENBLAS_NUM_THREADS=1 OMP_NUM_THREADS=1
php artisan migrate --force --no-interaction
if [ "$APP_ENV" = presentation ]; then
    php artisan db:seed --class=PresentationSeeder --force --no-interaction
fi
unset PRESENTATION_VERIFIER
php artisan queue:work --sleep=3 --timeout=150 --tries=2 &
worker=$!
php artisan serve --host=0.0.0.0 --port="${PORT:-10000}" --no-reload &
web=$!
trap 'kill "$worker" "$web" 2>/dev/null || true; exit 0' TERM INT
while kill -0 "$worker" && kill -0 "$web"; do sleep 5; done
exit 1
