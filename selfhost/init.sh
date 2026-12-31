#!/bin/sh
# Creates .env with fresh secrets. Never overwrites an existing one.
set -eu
cd "$(dirname "$0")"

if [ -e .env ]; then
    echo ".env already exists, nothing changed."
    exit 0
fi

if ! command -v openssl > /dev/null; then
    echo "Please install openssl first." >&2
    exit 1
fi

# As separate steps, so that a failure stops the script before it writes .env
app_key=$(openssl rand -base64 32)
db_password=$(openssl rand -hex 24)

umask 077
sed -e "s|^APP_KEY=.*|APP_KEY=base64:$app_key|" \
    -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$db_password|" \
    .env.example > .env
echo "Created selfhost/.env. Set APP_URL and an AI provider key in it, then run: docker compose up -d --build"
