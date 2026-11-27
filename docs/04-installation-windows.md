# 4. Installation Windows (développement local)

Cette procédure correspond à la machine de développement utilisée pour la Phase 1 : PHP 8.4.28 NTS, Composer 2.11.3, Node 26.13.1, npm 11.20.0 et MySQL 8.4.9 sur le port **3307**.

## 4.1 Prérequis

- PHP 8.4 avec extensions `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `dom`, `curl`, `zip`, `intl`, `bcmath`, `gd`.
- Composer 2.x.
- Node 26 et npm 11.
- MySQL 8.4 écoutant sur `127.0.0.1:3307`.
- Redis **non requis en local** : la configuration de dev utilise `database` pour cache, sessions et queues. Redis reste obligatoire en production.

Si PHP/Composer viennent d’être installés via winget, rechargez le PATH dans chaque nouveau PowerShell :

```powershell
$env:Path = [System.Environment]::GetEnvironmentVariable('Path','Machine') + ';' + [System.Environment]::GetEnvironmentVariable('Path','User')
```

Utilisez toujours `npm.cmd` sous PowerShell : `npm.ps1` est bloqué par la politique d’exécution par défaut.

## 4.2 Base de données

Créez un utilisateur dédié, jamais `root` :

```powershell
& "C:\Program Files\MySQL\MySQL Server 8.4\bin\mysql.exe" -h 127.0.0.1 -P 3307 -u root -p
```

Puis dans le shell MySQL :

```sql
CREATE DATABASE IF NOT EXISTS resto_manager CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS resto_manager_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'resto'@'127.0.0.1' IDENTIFIED BY 'resto_dev_secret';
GRANT ALL PRIVILEGES ON resto_manager.* TO 'resto'@'127.0.0.1';
GRANT ALL PRIVILEGES ON resto_manager_test.* TO 'resto'@'127.0.0.1';
FLUSH PRIVILEGES;
```

## 4.3 Installation automatisée

Depuis la racine du projet :

```powershell
.\scripts\windows\setup.ps1
```

Le script :

1. recharge le PATH ;
2. copie `.env.example` vers `.env` si nécessaire ;
3. applique la configuration locale (port 8100, MySQL 3307, `database` pour cache/session/queue, `FILESYSTEM_DISK=local`, `MAIL_MAILER=log`, démo activée) ;
4. génère `APP_KEY` seulement s’il est absent ;
5. installe les dépendances Composer et npm ;
6. exécute `php artisan migrate --seed --force` ;
7. compile les assets avec `npm.cmd run build`.

Options utiles :

```powershell
.\scripts\windows\setup.ps1 -SkipInstall       # dépendances déjà présentes
.\scripts\windows\setup.ps1 -SkipMigrate       # base déjà migrée
.\scripts\windows\setup.ps1 -Port 8101 -DbPort 3307
.\scripts\windows\setup.ps1 -DbName resto_manager -DbUser resto -DbPassword 'secret'
```

En cas d’erreur PSExecutionPolicy sur l’appel du script lui-même :

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\windows\setup.ps1
```

## 4.4 Installation manuelle

```powershell
cd "C:\Users\BOSS\Documents\Projet par défaut\resto-manager"

composer install
npm.cmd install

Copy-Item .env.example .env
php artisan key:generate

# Ajuster .env : APP_URL=http://127.0.0.1:8100, DB_PORT=3307,
# DB_DATABASE=resto_manager, DB_USERNAME=resto, DB_PASSWORD=resto_dev_secret,
# SESSION_DRIVER=database, CACHE_STORE=database, QUEUE_CONNECTION=database,
# FILESYSTEM_DISK=local, MAIL_MAILER=log, RESTO_DEMO_SEED=true

php artisan migrate --seed --force
npm.cmd run build
```

Les variables de sécurité Phase 12 sont déjà présentes dans `.env.example` : `RESTO_ENFORCE_MFA` (laissé à `false` en local pour les comptes démo), `RESTO_MFA_*`, `RESTO_API_*`, `RESTO_SYNC_*`, `RESTO_TOKEN_EXPIRATION_DAYS`, `TRUSTED_PROXIES`, `CORS_ALLOWED_ORIGINS`, `SANCTUM_TOKEN_EXPIRATION_MINUTES` et `BACKUP_*`. Pour tester les sauvegardes sur cette machine, renseigner les chemins absolus des binaires MySQL :

```powershell
$env:BACKUP_MYSQLDUMP='C:\Program Files\MySQL\MySQL Server 8.4\bin\mysqldump.exe'
$env:BACKUP_MYSQL='C:\Program Files\MySQL\MySQL Server 8.4\bin\mysql.exe'
$env:BACKUP_PASSPHRASE='phrase-de-test'
php artisan resto:backup --name=local-check
```

La procédure complète de restauration et les précautions associées sont dans le [runbook](08-runbook.md).

## 4.5 Lancement

```powershell
.\scripts\windows\dev.ps1
```

Le script utilise `concurrently` et démarre :

- `php artisan serve --host=127.0.0.1 --port=8100`
- `npm.cmd run dev`

Appuyez sur `Ctrl+C` pour arrêter les deux processus.

Sans script :

```powershell
php artisan serve --host=127.0.0.1 --port=8100
# dans un second terminal
npm.cmd run dev
```

> Le port 8000 est occupé par un autre service sur cette machine. Utilisez 8100. Si vous changez de port, mettez aussi `APP_URL` et `SANCTUM_STATEFUL_DOMAINS` à jour (le script `dev.ps1 -Port 8101` le fait automatiquement).

Ouvrez ensuite `http://127.0.0.1:8100/login`.

### Comptes locaux

| E-mail | Mot de passe | Rôle |
| --- | --- | --- |
| `owner@resto.test` | `Demo1234!` | Propriétaire, deux établissements |
| `manager@resto.test` | `Demo1234!` | Gérant, deux établissements |
| `cashier@resto.test` | `Demo1234!` | Caissier, Plateau uniquement |

Le seeder de démonstration ne s’exécute que si `APP_ENV=local|testing` **et** `RESTO_DEMO_SEED=true`. En production, aucun compte ni donnée fictive n’est créé.

## 4.6 Vérifications rapides

```powershell
npm.cmd run typecheck
npm.cmd run build
php artisan test --compact
vendor\bin\pint --format agent
php artisan route:list
php artisan about
```

Le diagnostic applicatif est disponible sur `/system` avec une permission `audit.view`. En local, il affiche « À surveiller » tant que `APP_DEBUG=true` : c’est attendu, pas une régression.

## 4.7 Dépannage

| Symptôme | Cause probable | Correction |
| --- | --- | --- |
| `Unable to locate file in Vite manifest` | Build absent ou obsolète | `npm.cmd run build` |
| `SQLSTATE[HY000] [2002]` | MySQL absent ou mauvais port | Vérifier `DB_PORT=3307` et le service MySQL |
| `Access denied for user 'resto'` | Utilisateur non créé ou mot de passe différent | Rejouer le SQL de la section 4.2 |
| 404 sur `/login` via `localhost:8000` | Autre service sur le port 8000 | Utiliser `127.0.0.1:8100` |
| `npm.ps1 cannot be loaded` | Politique PowerShell | Utiliser `npm.cmd` |
| Écran 403 « Aucune entreprise active » | `RESTO_DEMO_SEED=false` ou membership suspendu | Réactiver la démo puis `php artisan migrate:fresh --seed --force` |
| Thème sombre unexpected | Préférence stockée dans le navigateur | Utiliser le bouton de bascule dans l’en-tête |
| Redirection vers `/mfa/challenge` | Compte inscrit à la MFA ou `RESTO_ENFORCE_MFA=true` | Saisir un code TOTP ou un code de récupération |
| `Phrase secrète incorrecte ou sauvegarde altérée.` | `BACKUP_PASSPHRASE` erronée ou fichier modifié | Vérifier la phrase et le checksum ; aucune donnée n’a été effacée |
| `Format de sauvegarde inconnu` | Fichier non chiffré ou version différente | Régénérer une sauvegarde avec `resto:backup` |

## 4.8 Stack Docker optionnelle

Docker n’est pas installé sur la machine de référence ; ces fichiers sont fournis pour un environnement reproductible mais **non validés localement** :

```powershell
docker compose -f docker-compose.dev.yml up --build
```

Elle expose l’application sur `http://127.0.0.1:8100`, Vite sur `5173`, MySQL sur `3307` et Redis sur `6379`. La voie validée reste les scripts natifs ci-dessus.
