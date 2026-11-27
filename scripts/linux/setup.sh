#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
cd "$ROOT"

APP_PORT="${APP_PORT:-8100}"
DB_PORT="${DB_PORT:-3307}"
DB_NAME="${DB_NAME:-resto_manager}"
DB_USER="${DB_USER:-resto}"
DB_PASSWORD="${DB_PASSWORD:-resto_dev_secret}"
SKIP_INSTALL="${SKIP_INSTALL:-0}"
SKIP_MIGRATE="${SKIP_MIGRATE:-0}"

step() {
    printf '\n==> %s\n' "$1"
}

require() {
    if ! command -v "$1" >/dev/null 2>&1; then
        echo "La commande [$1] est introuvable. Installez-la puis relancez le script." >&2
        exit 1
    fi
}

upsert_env() {
    local key="$1"
    local value="$2"

    PHP_KEY="$key" PHP_VALUE="$value" PHP_ENV_FILE=".env" php -r '
        $key = (string) getenv("PHP_KEY");
        $value = (string) getenv("PHP_VALUE");
        $file = (string) getenv("PHP_ENV_FILE");
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        $pattern = "/^\\s*" . preg_quote($key, "/") . "\\s*=/";
        $found = false;

        foreach ($lines as $index => $line) {
            if (preg_match($pattern, $line) === 1) {
                $lines[$index] = $key . "=" . $value;
                $found = true;
            }
        }

        if (! $found) {
            $lines[] = $key . "=" . $value;
        }

        file_put_contents($file, implode(PHP_EOL, $lines) . PHP_EOL);
    '
}

step 'Vérification des prérequis'
require php
require composer
require npm

step 'Préparation du fichier .env'
if [[ ! -f .env ]]; then
    cp .env.example .env
    echo '.env créé depuis .env.example'
fi

upsert_env APP_ENV local
upsert_env APP_DEBUG true
upsert_env APP_URL "http://127.0.0.1:${APP_PORT}"
upsert_env DB_CONNECTION mysql
upsert_env DB_HOST 127.0.0.1
upsert_env DB_PORT "$DB_PORT"
upsert_env DB_DATABASE "$DB_NAME"
upsert_env DB_USERNAME "$DB_USER"
upsert_env DB_PASSWORD "$DB_PASSWORD"
upsert_env SESSION_DRIVER database
upsert_env SESSION_ENCRYPT false
upsert_env SESSION_SECURE_COOKIE false
upsert_env CACHE_STORE database
upsert_env QUEUE_CONNECTION database
upsert_env FILESYSTEM_DISK local
upsert_env MAIL_MAILER log
upsert_env RESTO_DEMO_SEED true
upsert_env SANCTUM_STATEFUL_DOMAINS "127.0.0.1:${APP_PORT},localhost:${APP_PORT}"

if ! grep -Eq '^APP_KEY=base64:.+$' .env; then
    step 'Génération de APP_KEY'
    php artisan key:generate --force --no-interaction
fi

if [[ "$SKIP_INSTALL" != '1' ]]; then
    step 'Installation des dépendances Composer'
    composer install --no-interaction --prefer-dist

    step 'Installation des dépendances npm'
    npm install --no-audit --no-fund
fi

if [[ "$SKIP_MIGRATE" != '1' ]]; then
    step 'Migrations et seeders locaux'
    php artisan migrate --seed --force --no-interaction
fi

step 'Build des assets'
npm run build

echo
echo 'Installation terminée.'
echo "Application : http://127.0.0.1:${APP_PORT}/login"
echo "Lancement   : ./scripts/linux/dev.sh"
echo 'Comptes démo : owner@resto.test / manager@resto.test / cashier@resto.test (Demo1234!)'
