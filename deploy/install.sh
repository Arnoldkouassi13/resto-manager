#!/usr/bin/env bash
#
# Installation initiale de RESTO MANAGER sur un VPS Ubuntu 24.04
# (Hostinger KVM ou équivalent) : Nginx, PHP 8.4, MySQL, Redis, Node, Composer.
#
# Utilisation, depuis une session root :
#
#   curl -fsSL https://raw.githubusercontent.com/Arnoldkouassi13/resto-manager/main/deploy/install.sh -o install.sh
#   sudo DOMAIN=resto.tondomaine.com bash install.sh
#
# Variables optionnelles :
#   DOMAIN            domaine réel (obligatoire)
#   APP_DIR           /var/www/resto-manager
#   DEPLOY_USER       deploy
#   PHP_VERSION       8.4
#   MYSQL_MAJOR       8.4 (8.0 pour rester sur le paquet Ubuntu)
#   DB_NAME           resto_manager
#   DB_USER           resto_manager
#   REPO_URL          https://github.com/Arnoldkouassi13/resto-manager.git
#   TLS_EMAIL         adresse pour Let's Encrypt (défaut : admin@DOMAIN)
#   ENABLE_TLS        auto (désactiver avec 0)
#   ENABLE_UFW        1
#
# Le script est réexécutable : les secrets déjà présents dans .env sont réutilisés.

set -Eeuo pipefail

DOMAIN="${DOMAIN:-}"
APP_DIR="${APP_DIR:-/var/www/resto-manager}"
DEPLOY_USER="${DEPLOY_USER:-deploy}"
PHP_VERSION="${PHP_VERSION:-8.4}"
MYSQL_MAJOR="${MYSQL_MAJOR:-8.4}"
DB_NAME="${DB_NAME:-resto_manager}"
DB_USER="${DB_USER:-resto_manager}"
REPO_URL="${REPO_URL:-https://github.com/Arnoldkouassi13/resto-manager.git}"
ENABLE_TLS="${ENABLE_TLS:-auto}"
ENABLE_UFW="${ENABLE_UFW:-1}"

info() { printf '\n\033[1;34m==> %s\033[0m\n' "$1"; }
warn() { printf '\033[1;33m/!\\ %s\033[0m\n' "$1"; }
fail() { printf '\n\033[1;31mERREUR : %s\033[0m\n' "$1" >&2; exit 1; }

trap 'printf "\n\033[1;31mÉchec à la ligne %s. Corrige le point signalé puis relance le script.\033[0m\n" "$LINENO" >&2' ERR

[ "$(id -u)" -eq 0 ] || fail "Ce script doit être lancé en root (ou via sudo)."
[ -n "$DOMAIN" ] || fail "DOMAIN est obligatoire. Exemple : sudo DOMAIN=resto.tondomaine.com bash install.sh"

TLS_EMAIL="${TLS_EMAIL:-admin@${DOMAIN}}"

export DEBIAN_FRONTEND=noninteractive

gen_secret() {
    # cut évite le SIGPIPE de head sous pipefail, qui ferait échouer le script.
    openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | cut -c1-28
}

validate_secret() {
    local name="$1" value="$2"
    case "$value" in
        *[!A-Za-z0-9._-]*)
            fail "$name contient un caractère non supporté (autorisés : lettres, chiffres, . _ -)."
            ;;
    esac
}

read_env() {
    local key="$1"
    local value=""
    if [ -f "$APP_DIR/.env" ]; then
        value="$(grep -E "^${key}=" "$APP_DIR/.env" 2>/dev/null | head -n 1 | cut -d= -f2- || true)"
    fi
    printf '%s' "$value"
}

set_env() {
    local key="$1"
    local value="$2"
    if grep -qE "^${key}=" "$APP_DIR/.env"; then
        sed -i "s|^${key}=.*|${key}=${value}|" "$APP_DIR/.env"
    else
        printf '%s=%s\n' "$key" "$value" >> "$APP_DIR/.env"
    fi
}

CODENAME="$(. /etc/os-release && printf '%s' "${VERSION_CODENAME:-}")"
[ -n "$CODENAME" ] || fail "Distribution non reconnue (VERSION_CODENAME absent)."

# --- Paquets de base -------------------------------------------------------

info "Mise à jour du système et paquets de base"
apt-get update -qq
apt-get install -y -qq ca-certificates curl git unzip gnupg lsb-release \
    ufw software-properties-common apt-transport-https

# --- PHP -------------------------------------------------------------------

info "Installation de PHP ${PHP_VERSION}"
if ! command -v "php${PHP_VERSION}" >/dev/null 2>&1; then
    add-apt-repository -y ppa:ondrej/php >/dev/null
    apt-get update -qq
fi

apt-get install -y -qq \
    "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-mysql" \
    "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-xml" "php${PHP_VERSION}-curl" \
    "php${PHP_VERSION}-zip" "php${PHP_VERSION}-intl" "php${PHP_VERSION}-bcmath" \
    "php${PHP_VERSION}-gd" "php${PHP_VERSION}-redis" "php${PHP_VERSION}-opcache"

update-alternatives --set php "/usr/bin/php${PHP_VERSION}" >/dev/null 2>&1 || true

# --- MySQL -----------------------------------------------------------------

install_mysql() {
    if command -v mysqld >/dev/null 2>&1; then
        info "MySQL déjà présent : $(mysql --version)"
        return 0
    fi

    if [ "$MYSQL_MAJOR" = "8.4" ]; then
        info "Ajout du dépôt officiel MySQL 8.4"
        if curl -fsSL https://repo.mysql.com/RPM-GPG-KEY-mysql-2023 -o /tmp/mysql.gpg.key \
            && gpg --dearmor < /tmp/mysql.gpg.key > /usr/share/keyrings/mysql.gpg \
            && printf 'deb [signed-by=/usr/share/keyrings/mysql.gpg] http://repo.mysql.com/apt/ubuntu/ %s mysql-8.4-lts\n' "$CODENAME" > /etc/apt/sources.list.d/mysql.list \
            && apt-get update -qq \
            && apt-get install -y -qq mysql-server; then
            info "MySQL installé : $(mysql --version)"
            return 0
        fi
        warn "Dépôt MySQL 8.4 indisponible : repli sur le paquet MySQL d'Ubuntu."
        rm -f /etc/apt/sources.list.d/mysql.list
        apt-get update -qq || true
    fi

    apt-get install -y -qq mysql-server
    info "MySQL installé : $(mysql --version)"
}

install_mysql

systemctl enable --now mysql >/dev/null 2>&1 \
    || systemctl enable --now mysqld >/dev/null 2>&1 \
    || true

# --- Redis -----------------------------------------------------------------

info "Installation de Redis"
apt-get install -y -qq redis-server

DB_PASSWORD="${DB_PASSWORD:-$(read_env DB_PASSWORD)}"
DB_PASSWORD="${DB_PASSWORD:-$(gen_secret)}"
REDIS_PASSWORD="${REDIS_PASSWORD:-$(read_env REDIS_PASSWORD)}"
REDIS_PASSWORD="${REDIS_PASSWORD:-$(gen_secret)}"
BACKUP_PASSPHRASE="${BACKUP_PASSPHRASE:-$(read_env BACKUP_PASSPHRASE)}"
BACKUP_PASSPHRASE="${BACKUP_PASSPHRASE:-$(gen_secret)}"

validate_secret "DB_PASSWORD" "$DB_PASSWORD"
validate_secret "REDIS_PASSWORD" "$REDIS_PASSWORD"
validate_secret "BACKUP_PASSPHRASE" "$BACKUP_PASSPHRASE"

if grep -qE '^requirepass ' /etc/redis/redis.conf; then
    sed -i "s|^requirepass .*|requirepass ${REDIS_PASSWORD}|" /etc/redis/redis.conf
else
    printf '\nrequirepass %s\n' "$REDIS_PASSWORD" >> /etc/redis/redis.conf
fi
sed -i 's|^supervised .*|supervised systemd|' /etc/redis/redis.conf
systemctl enable --now redis-server >/dev/null 2>&1
systemctl restart redis-server

# --- Node et Composer ------------------------------------------------------

if ! command -v node >/dev/null 2>&1; then
    info "Installation de Node.js 22"
    curl -fsSL https://deb.nodesource.com/setup_22.x -o /tmp/nodesource.sh
    bash /tmp/nodesource.sh >/dev/null
    apt-get install -y -qq nodejs
fi

if ! command -v composer >/dev/null 2>&1; then
    info "Installation de Composer"
    curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
    php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
    rm -f /tmp/composer-setup.php
fi

# --- Utilisateur de déploiement -------------------------------------------

info "Utilisateur de déploiement : ${DEPLOY_USER}"
if ! id -u "$DEPLOY_USER" >/dev/null 2>&1; then
    adduser --disabled-password --gecos "" "$DEPLOY_USER" >/dev/null
fi
usermod -aG www-data "$DEPLOY_USER"
if [ -f /root/.ssh/authorized_keys ] && [ ! -s "/home/${DEPLOY_USER}/.ssh/authorized_keys" ]; then
    install -d -m 700 -o "$DEPLOY_USER" -g "$DEPLOY_USER" "/home/${DEPLOY_USER}/.ssh"
    install -m 600 -o "$DEPLOY_USER" -g "$DEPLOY_USER" /root/.ssh/authorized_keys "/home/${DEPLOY_USER}/.ssh/authorized_keys"
fi

# --- Base de données -------------------------------------------------------

info "Création de la base ${DB_NAME} et de l'utilisateur ${DB_USER}"
mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASSWORD}';
ALTER USER '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASSWORD}';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES,
      LOCK TABLES, CREATE TEMPORARY TABLES, SHOW VIEW, TRIGGER, EVENT
  ON \`${DB_NAME}\`.* TO '${DB_USER}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

# --- Code de l'application -------------------------------------------------

info "Dépôt du code dans ${APP_DIR}"
install -d -o "$DEPLOY_USER" -g "$DEPLOY_USER" "$(dirname "$APP_DIR")"
if [ ! -d "$APP_DIR/.git" ]; then
    if [ -e "$APP_DIR" ] && [ -n "$(ls -A "$APP_DIR" 2>/dev/null)" ]; then
        fail "$APP_DIR existe déjà sans dépôt Git. Déplace ou vide ce dossier avant de relancer."
    fi
    sudo -H -u "$DEPLOY_USER" git clone "$REPO_URL" "$APP_DIR"
else
    info "Dépôt déjà présent : clone ignoré"
fi

if [ ! -f "$APP_DIR/.env" ]; then
    cp "$APP_DIR/.env.example" "$APP_DIR/.env"
    chown "$DEPLOY_USER:$DEPLOY_USER" "$APP_DIR/.env"
fi

info "Configuration .env"
set_env APP_NAME '"Resto Manager"'
set_env APP_ENV production
set_env APP_DEBUG false
set_env APP_URL "https://${DOMAIN}"
set_env FORCE_HTTPS true
set_env DB_CONNECTION mysql
set_env DB_HOST 127.0.0.1
set_env DB_PORT 3306
set_env DB_DATABASE "$DB_NAME"
set_env DB_USERNAME "$DB_USER"
set_env DB_PASSWORD "$DB_PASSWORD"
set_env REDIS_CLIENT predis
set_env REDIS_HOST 127.0.0.1
set_env REDIS_PASSWORD "$REDIS_PASSWORD"
set_env REDIS_PORT 6379
set_env SESSION_DRIVER redis
set_env CACHE_STORE redis
set_env QUEUE_CONNECTION redis
set_env FILESYSTEM_DISK local
set_env TRUSTED_PROXIES 127.0.0.1
set_env CORS_ALLOWED_ORIGINS "https://${DOMAIN}"
set_env SANCTUM_STATEFUL_DOMAINS "$DOMAIN"
set_env BACKUP_PASSPHRASE "$BACKUP_PASSPHRASE"
set_env BACKUP_MYSQLDUMP /usr/bin/mysqldump
set_env BACKUP_MYSQL /usr/bin/mysql
set_env RESTO_DEMO_SEED false
chown "$DEPLOY_USER:$DEPLOY_USER" "$APP_DIR/.env"

info "Dépendances PHP"
sudo -H -u "$DEPLOY_USER" bash -lc "cd '$APP_DIR' && composer install --no-dev --optimize-autoloader --no-interaction --no-progress"

info "Clé d'application"
if grep -qE '^APP_KEY=$' "$APP_DIR/.env"; then
    sudo -H -u "$DEPLOY_USER" php "$APP_DIR/artisan" key:generate --force
fi

info "Assets frontend"
sudo -H -u "$DEPLOY_USER" bash -lc "cd '$APP_DIR' && npm ci --no-audit --no-fund && npm run build"

info "Migrations"
sudo -H -u "$DEPLOY_USER" php "$APP_DIR/artisan" migrate --force

info "Caches et lien de stockage"
sudo -H -u "$DEPLOY_USER" php "$APP_DIR/artisan" storage:link >/dev/null 2>&1 || true
sudo -H -u "$DEPLOY_USER" php "$APP_DIR/artisan" optimize

info "Droits des dossiers"
chown -R "$DEPLOY_USER":www-data "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"
chmod -R 775 "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"

# --- Nginx -----------------------------------------------------------------

info "Configuration Nginx pour ${DOMAIN}"
NGINX_CONF=/etc/nginx/sites-available/resto-manager.conf
if [ -f "$NGINX_CONF" ] && [ -f "/etc/letsencrypt/live/${DOMAIN}/fullchain.pem" ]; then
    info "Configuration Nginx déjà complétée par Certbot : réécriture ignorée"
else
    sed -e "s|resto.tondomaine.com|${DOMAIN}|g" \
        -e "s|/var/www/resto-manager|${APP_DIR}|g" \
        -e "s|php8.4-fpm|php${PHP_VERSION}-fpm|g" \
        "$APP_DIR/deploy/nginx.conf" > "$NGINX_CONF"
fi
ln -sf /etc/nginx/sites-available/resto-manager.conf /etc/nginx/sites-enabled/resto-manager.conf
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl enable --now nginx >/dev/null 2>&1
systemctl reload nginx

systemctl enable --now "php${PHP_VERSION}-fpm" >/dev/null 2>&1
systemctl restart "php${PHP_VERSION}-fpm"

# --- Pare-feu --------------------------------------------------------------

if [ "$ENABLE_UFW" = "1" ]; then
    info "Pare-feu"
    SSH_PORT="$(sshd -T 2>/dev/null | awk '/^port /{print $2; exit}')"
    ufw allow "${SSH_PORT:-22}/tcp" >/dev/null
    ufw allow 'Nginx Full' >/dev/null
    ufw --force enable >/dev/null
fi

# --- HTTPS -----------------------------------------------------------------

TLS_DONE=0
if [ "$ENABLE_TLS" != "0" ]; then
    if [ -f "/etc/letsencrypt/live/${DOMAIN}/fullchain.pem" ]; then
        info "Certificat déjà présent pour ${DOMAIN}"
        TLS_DONE=1
    else
        SERVER_IP="$(curl -fsS https://api.ipify.org || true)"
        DNS_IP="$(getent ahostsv4 "$DOMAIN" | awk 'NR==1{print $1}' || true)"
        if [ -n "$SERVER_IP" ] && [ "$SERVER_IP" = "$DNS_IP" ]; then
            info "Émission du certificat Let's Encrypt"
            apt-get install -y -qq certbot python3-certbot-nginx
            if certbot --nginx -d "$DOMAIN" --redirect -m "$TLS_EMAIL" --agree-tos -n; then
                TLS_DONE=1
            else
                warn "Certbot a échoué : le domaine ne répond peut-être pas encore sur le port 80."
            fi
        else
            warn "DNS non propagé : ${DOMAIN} ne pointe pas encore vers ${SERVER_IP:-ce serveur}."
            warn "Relance plus tard : sudo ENABLE_TLS=auto DOMAIN=${DOMAIN} bash $0"
        fi
    fi
fi

if [ "$TLS_DONE" = "1" ]; then
    systemctl reload nginx
else
    warn "Pas de certificat HTTPS pour l'instant : les cookies sécurisés empêchent la connexion en HTTP simple."
    warn "Pointe le DNS vers ce serveur puis relance : sudo DOMAIN=${DOMAIN} bash $0"
fi

# --- Résumé ----------------------------------------------------------------

cat <<SUMMARY

====================================================================
 RESTO MANAGER est installé.
====================================================================
 URL             : https://${DOMAIN}$( [ "$TLS_DONE" = "1" ] || printf ' (HTTP seulement : certificat non émis)' )
 Dossier         : ${APP_DIR}
 Utilisateur     : ${DEPLOY_USER}
 Base de données : ${DB_NAME} (${DB_USER}@127.0.0.1)
 MySQL           : $(mysql --version | awk '{print $5}' | tr -d ',')

 Secrets générés (également enregistrés dans .env) :
   DB_PASSWORD        = ${DB_PASSWORD}
   REDIS_PASSWORD     = ${REDIS_PASSWORD}
   BACKUP_PASSPHRASE  = ${BACKUP_PASSPHRASE}

 À faire ensuite :
   1. Google Cloud → Clients → URI de redirection :
        https://${DOMAIN}/auth/google/callback
   2. Renseigner GOOGLE_CLIENT_ID et GOOGLE_CLIENT_SECRET dans ${APP_DIR}/.env
      puis : sudo -u ${DEPLOY_USER} php ${APP_DIR}/artisan optimize
   3. Créer le premier compte via https://${DOMAIN}/register
   4. Mises à jour : ${APP_DIR}/deploy/deploy.sh
   5. Courriel (notifications) : renseigner MAIL_* puis relancer artisan optimize
====================================================================
SUMMARY
