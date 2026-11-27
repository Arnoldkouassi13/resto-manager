#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
cd "$ROOT"

APP_PORT="${APP_PORT:-8100}"

step() {
    printf '\n==> %s\n' "$1"
}

require() {
    if ! command -v "$1" >/dev/null 2>&1; then
        echo "La commande [$1] est introuvable. Lancez d'abord setup.sh." >&2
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

require php
require npm

if [[ ! -f .env ]]; then
    echo "Le fichier .env est absent. Lancez ./scripts/linux/setup.sh." >&2
    exit 1
fi

if [[ ! -f vendor/autoload.php || ! -x node_modules/.bin/concurrently ]]; then
    echo "Les dépendances sont absentes. Lancez ./scripts/linux/setup.sh." >&2
    exit 1
fi

upsert_env APP_URL "http://127.0.0.1:${APP_PORT}"
upsert_env SANCTUM_STATEFUL_DOMAINS "127.0.0.1:${APP_PORT},localhost:${APP_PORT}"

step "Démarrage sur http://127.0.0.1:${APP_PORT} (Ctrl+C pour arrêter)"
exec ./node_modules/.bin/concurrently \
    "php artisan serve --host=127.0.0.1 --port=${APP_PORT} --no-interaction" \
    'npm run dev'
