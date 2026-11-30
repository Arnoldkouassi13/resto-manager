#!/usr/bin/env bash
#
# Mise à jour de RESTO MANAGER sur un VPS Linux
# (Nginx + PHP-FPM + MySQL + Redis).
#
# Utilisation :
#   ./deploy/deploy.sh
#
# Variables optionnelles :
#   APP_DIR=/var/www/resto-manager   dossier de l'application
#   PHP_BIN=php                      binaire PHP
#   PHP_FPM_SERVICE=php8.4-fpm       service PHP-FPM à recharger
#   SKIP_BACKUP=1                    ne pas lancer la sauvegarde préalable
#   SKIP_BUILD=1                     ne pas réinstaller ni compiler les assets

set -Eeuo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
PHP_BIN="${PHP_BIN:-php}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.4-fpm}"

cd "$APP_DIR"

info() { printf '\n\033[1;34m==> %s\033[0m\n' "$1"; }
warn() { printf '\033[1;33m/!\\ %s\033[0m\n' "$1"; }
fail() { printf '\n\033[1;31mERREUR : %s\033[0m\n' "$1" >&2; exit 1; }

[ -f artisan ] || fail "artisan introuvable : APP_DIR vaut $APP_DIR."
[ -f .env ] || fail ".env manquant. Copie .env.example puis renseigne les valeurs de production."

for binary in "$PHP_BIN" composer git; do
    command -v "$binary" >/dev/null 2>&1 || fail "Commande introuvable : $binary."
done

if [ "${SKIP_BUILD:-0}" != "1" ]; then
    for binary in node npm; do
        command -v "$binary" >/dev/null 2>&1 \
            || fail "Commande introuvable : $binary (ou relance avec SKIP_BUILD=1)."
    done
fi

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    fail "Des fichiers suivis sont modifiés localement. Commit ou stash avant de déployer."
fi

MAINTENANCE=0
cleanup() {
    if [ "$MAINTENANCE" -eq 1 ]; then
        "$PHP_BIN" artisan up >/dev/null 2>&1 || true
    fi
}
on_error() {
    printf '\n\033[1;31mDéploiement interrompu.\033[0m Consulte storage/logs/laravel.log puis relance.\n' >&2
}
trap cleanup EXIT
trap on_error ERR

if [ "${SKIP_BACKUP:-0}" = "1" ]; then
    warn "Sauvegarde ignorée (SKIP_BACKUP=1)."
else
    info "Sauvegarde chiffrée avant déploiement"
    "$PHP_BIN" artisan resto:backup --name=avant-deploiement \
        || fail "Sauvegarde impossible. Vérifie BACKUP_PASSPHRASE et mysqldump, ou utilise SKIP_BACKUP=1."
fi

info "Récupération du code (fast-forward uniquement)"
git pull --ff-only

info "Dépendances PHP (production)"
composer install --no-dev --optimize-autoloader --no-interaction --no-progress

if [ "${SKIP_BUILD:-0}" = "1" ]; then
    warn "Assets frontend non recompilés (SKIP_BUILD=1)."
else
    info "Assets frontend"
    npm ci --no-audit --no-fund
    npm run build
fi

info "Passage en maintenance"
"$PHP_BIN" artisan down --retry=30
MAINTENANCE=1

info "Migrations"
"$PHP_BIN" artisan migrate --force

info "Caches de production"
"$PHP_BIN" artisan optimize

if [ ! -L public/storage ]; then
    "$PHP_BIN" artisan storage:link >/dev/null 2>&1 || warn "Lien storage ignoré."
fi

"$PHP_BIN" artisan up
MAINTENANCE=0

info "Rechargement de PHP-FPM"
if command -v sudo >/dev/null 2>&1 && sudo -n systemctl reload "$PHP_FPM_SERVICE" 2>/dev/null; then
    printf 'PHP-FPM (%s) rechargé.\n' "$PHP_FPM_SERVICE"
else
    warn "Rechargement automatique impossible : lance 'sudo systemctl reload $PHP_FPM_SERVICE'."
    warn "Sans ce rechargement, OPcache peut continuer à servir l'ancien code."
fi

info "Déploiement terminé"
"$PHP_BIN" artisan about --only=environment || true
