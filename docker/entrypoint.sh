#!/bin/sh
set -e

# Wait for PostgreSQL to accept connections (bounded).
attempt=0
until php -r 'try { new PDO("pgsql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); exit(0); } catch (Throwable $e) { exit(1); }' 2>/dev/null; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 30 ]; then
        echo "PostgreSQL is not reachable at ${DB_HOST}:${DB_PORT}" >&2
        exit 1
    fi
    sleep 2
done

if [ "${CERTWATCH_SKIP_MIGRATE:-0}" != "1" ]; then
    php artisan migrate --force
fi

exec "$@"
