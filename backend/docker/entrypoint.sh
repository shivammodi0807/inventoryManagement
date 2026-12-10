#!/bin/sh
# Shared entrypoint for the api, queue, scheduler and reverb containers.
# Only the container with RUN_MIGRATIONS=true prepares the database.
set -e

if [ ! -f .env ]; then
    cp .env.example .env
fi

# Copy the settings from docker-compose into .env. Environment variables alone
# are not enough: `php artisan serve` starts its worker process with only a few
# variables passed through, so the workers would read .env and miss them.
env | grep -E '^(APP_KEY|APP_ENV|APP_DEBUG|APP_URL|FRONTEND_URL|SANCTUM_STATEFUL_DOMAINS|DB_[A-Z_]+|QUEUE_CONNECTION|CACHE_STORE|SESSION_DRIVER|BROADCAST_CONNECTION|REVERB_[A-Z_]+|ML_SERVICE_URL)=' |
while IFS= read -r line; do
    key=${line%%=*}
    value=${line#*=}
    if grep -q "^${key}=" .env; then
        awk -v k="$key" -v v="$value" 'BEGIN { FS = OFS = "=" } $1 == k { print k "=" v; next } { print }' .env > .env.tmp && mv .env.tmp .env
    else
        echo "${key}=${value}" >> .env
    fi
done

if ! grep -q '^APP_KEY=base64:' .env; then
    php artisan key:generate --force --no-interaction
fi

if [ "$RUN_MIGRATIONS" = "true" ]; then
    php artisan migrate --force --no-interaction

    if [ "$SEED_DEMO_DATA" = "true" ]; then
        USERS=$(php artisan tinker --execute='echo \App\Models\Auth\User::count();' 2>/dev/null | tail -n 1)
        if [ "$USERS" = "0" ]; then
            echo "Empty database: seeding demo data..."
            php artisan db:seed --force --no-interaction
            # Queue a first training run so forecasts use the AI model straight away
            # instead of waiting for the nightly schedule. The queue worker picks it up.
            php artisan tinker --execute='dispatch(new \App\Modules\Analytics\Jobs\TrainPredictiveModels);'
        fi
    fi
fi

exec "$@"
