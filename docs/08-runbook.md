# 8. Runbook d’exploitation

Ce runbook décrit les opérations réellement exécutables sur RESTO MANAGER après la Phase 12. Il s’adresse à l’équipe qui héberge l’application : mise en production, sauvegardes, restaurations, supervision et incidents. Aucune commande ci-dessous ne crée de donnée fictive en production.

## 8.1 Périmètre et prérequis

- PHP 8.4, Laravel 13.44.1, MySQL 8.4.9, Redis en production, Nginx en reverse proxy.
- Le code ne dépend d’aucun service externe pour la MFA, la PWA, les PDF ou les sauvegardes.
- Un utilisateur MySQL dédié, avec droits `SELECT`, `INSERT`, `UPDATE`, `DELETE`, `CREATE`, `DROP`, `ALTER`, `REFERENCES`, `LOCK TABLES` sur la seule base de l’application.
- Les binaires `mysqldump` et `mysql` doivent être présents sur l’hôte ; sous Windows local, leurs chemins absolus sont définis dans `BACKUP_MYSQLDUMP` et `BACKUP_MYSQL`.
- Une phrase secrète `BACKUP_PASSPHRASE` distincte des mots de passe d’application, conservée hors du dépôt et hors du même serveur que les sauvegardes.

Variables minimales à vérifier avant toute opération :

```powershell
php artisan config:show database.default
php artisan config:show resto.security.enforce_mfa
php artisan config:show resto.backup.directory
php artisan config:show sanctum.expiration
```

## 8.2 Démarrage et arrêt

En production, PHP-FPM et Nginx sont gérés par le système. En local sous Windows :

```powershell
php artisan serve --host=127.0.0.1 --port=8100
npm.cmd run dev
```

Après chaque modification frontend, `npm.cmd run build` doit être rejoué ; sans manifeste Vite à jour, les pages Inertia ne s’affichent pas.

## 8.3 Migrations et jeu démo

```powershell
php artisan migrate --force
php artisan migrate:rollback --step=1 --force
php artisan migrate --force
```

`migrate:fresh --seed --force` détruit la base : uniquement en local ou en `testing`, avec `RESTO_DEMO_SEED=true`. Le seeder refusera de s’exécuter en production. En production, utiliser uniquement `migrate --force` après une sauvegarde chiffrée.

Le schéma compte **34 migrations** et **80 tables métier** (88 tables au total avec les tables Laravel et la table `migrations`). Le catalogue figé reste **46 permissions / 9 rôles**.

## 8.4 Sauvegardes chiffrées

La commande `resto:backup` exporte la base avec `mysqldump --single-transaction`, puis chiffre le SQL avec `BackupCrypto` (AES-256-CBC, PBKDF2-SHA256 100 000 itérations, HMAC-SHA256 et checksum SHA-256). Aucun binaire `openssl` n’est requis : l’extension PHP OpenSSL suffit.

```powershell
php artisan resto:backup --name=avant-deploiement
```

Sortie attendue : chemin du fichier `YYYYmmdd-HHMMSS-<nom>.sql.enc`, nombre de tables, taille du SQL, SHA-256 du plaintext. Les fichiers sont écrits dans `storage/app/backups` avec des droits `0700`/`0600` (chmod explicite) et purgés après `BACKUP_RETAIN_DAYS` jours (14 par défaut). L’enveloppe chiffrée contient l’empreinte `resto-table-counts:v1` (lignes par table) couverte par le HMAC.

Le fichier chiffré ne contient ni SQL en clair ni nom de table. Une phrase incorrecte ou une altération est détectée avant toute restauration.

**Fréquence recommandée :** avant chaque migration, chaque déploiement, et une fois par jour en production avec copie hors du serveur applicatif. La rétention locale ne remplace pas une copie externe.

## 8.5 Restauration réelle

La restauration est destructive : elle supprime toutes les tables courantes avant d’importer la sauvegarde. Elle crée d’abord une sauvegarde de sécurité de l’état courant.

Procédure :

1. Vérifier le fichier et sa date : `Get-ChildItem storage\app\backups`.
2. Vérifier la phrase secrète : `php artisan config:show resto.backup.passphrase` ne doit pas être vide.
3. Mettre l’application en maintenance : `php artisan down --secret="<jeton>"`.
4. Restaurer :

```powershell
php artisan resto:restore 20261127-144217-phase12-seeded.sql.enc --force
```

5. Vérifier la sortie : `Restauration vérifiée : 88 tables, 34 migrations, 3 utilisateurs.` La commande compare le nombre de tables du dump au nombre réel, exige au moins une migration et au moins un utilisateur, puis compare le nombre de lignes de chaque table à l’empreinte chiffrée. Une sauvegarde sans empreinte déclenche un avertissement explicite (`vérification partielle`).
6. Contrôler l’intégrité applicative :

```powershell
php artisan migrate:status
php artisan route:list --name=health
curl.exe https://<domain>/api/v1/health
```

7. Contrôler les données métier dans `/system`, puis rouvrir : `php artisan up`.

Si la vérification échoue, la sauvegarde de sécurité `pre-restore-<date>.sql.enc` créée au début de la commande reste disponible : restaurer cette dernière avec la même procédure.

Une phrase secrète erronée affiche `Phrase secrète incorrecte ou sauvegarde altérée.` et n’efface rien : le contrôle HMAC est effectué avant la suppression des tables.

## 8.6 Supervision

- `GET /api/v1/health` répond `{"status":"ok","timestamp":...}` sans authentification et exécute uniquement `select 1` : à utiliser comme sonde Nginx/load balancer.
- `/system` (permission `audit.view`) affiche les diagnostics complets (`SystemHealth`) : DB, cache, filesystem, stockage, configuration, fuseau, versions, migrations et files d’attente.
- `audit_logs` est append-only : `auth.login`, `auth.login_failed`, `auth.logout`, `auth.mfa_*`, `token.created`, `token.revoked`, `sync.sale_replayed`, `sync.sale_conflict`, `cash.session_*`, changements RBAC et paramètres.
- `AlertService::scan()` tourne depuis le tableau de bord : retards de commande > 20 min, stock ≤ 5 unités, session caisse ouverte > 12 h.
- `sync_events` trace chaque `synced`/`conflict` avec la clé d’idempotence ; `notifications` déduplique les alertes par utilisateur.

En production, externaliser les logs applicatifs et rendre le journal d’audit accessible en lecture seule avec une rétention conforme à la politique de l’entreprise.

## 8.7 Sécurité et comptes

- `RESTO_ENFORCE_MFA=false` par défaut. La variable est évaluée dans **tous** les environnements ; la positionner à `true` impose la MFA aux propriétaires et administrateurs plateforme, y compris en `local`/`testing`. Les comptes déjà inscrits restent toujours soumis à la vérification.
- Inscription : `/mfa/setup` (mot de passe + code TOTP ; secret TOTP chiffré, codes de récupération hachés à usage unique). Challenge : `/mfa/challenge`. Fenêtre TOTP ±1 période de 30 s. Activer ou désactiver la MFA révoque les jetons existants.
- En cas de perte de l’application TOTP, utiliser un code de récupération puis régénérer la série depuis `/mfa/challenge` avec un TOTP actuel **et** le mot de passe. Si tous les codes sont épuisés, un administrateur peut désactiver la MFA du compte en base après vérification d’identité, puis forcer une nouvelle inscription.
- Limiteurs : `login` (5/min par e-mail/IP, appliqué dans `LoginRequest`), `api` (120/min par utilisateur ou IP), `sync` (30/min par utilisateur et tenant), `mfa` (5/min par utilisateur ou IP).
- Tokens Sanctum : création et révocation via `GET/POST/DELETE /api/v1/tokens`, uniquement depuis une session web de première partie MFA-vérifiée ; un bearer token ne peut pas gérer les jetons. Expiration `SANCTUM_TOKEN_EXPIRATION_MINUTES=43200` (30 jours) et `RESTO_TOKEN_EXPIRATION_DAYS=30`. Portées limitées aux permissions réelles du titulaire, avec marqueur interne `mfa-verified` ; la synchronisation Bearer exige `sales.create`. Révoquer immédiatement tout jeton suspect.
- Proxies : `TRUSTED_PROXIES` doit contenir la liste exacte des IP du reverse proxy, jamais `*`. Les en-têtes `X-Forwarded-*` ne sont acceptés que depuis ces IP.
- Aucun WebSocket : le polling Inertia v3 est utilisé avec `mode: 'rest'` et pause en arrière-plan.

## 8.8 Incidents courants

| Symptôme | Diagnostic | Action |
| --- | --- | --- |
| `429` sur `/api/v1/*` | Limiteur `api` ou `sync` atteint | Attendre la fenêtre, vérifier l’appelant, augmenter la limite configurée si légitime |
| Conflit `409` à la sync hors ligne | Prix/date/établissement divergents | L’écran affiche client/serveur ; corriger le brouillon ou le réémettre avec la même clé |
| Vente en `draft` non validée | Sync hors ligne ou caisse non finalisée | Ouvrir `/sales`, vérifier `source = offline`, valider en caisse pour consommer le stock |
| Session caisse bloquée | Session ouverte > 12 h ou verification échouée | Contrôler `cash_sessions.status`, clôturer avec le montant compté ; une seule session ouverte par établissement |
| Stock négatif impossible | Contrainte SQL + verrou `FOR UPDATE` | Vérifier les `stock_movements` et réajuster par mouvement d’entrée, jamais par UPDATE direct |
| `403 mfa_required` en JSON | Challenge MFA non validé | Rediriger l’utilisateur vers `/mfa/challenge` puis renouveler la requête |
| Échec de restauration « utilisateurs 0 » | Sauvegarde prise sur une base vide | Refaire une sauvegarde après `migrate:fresh --seed` en local ou vérifier la base source |
| `Unable to locate file in Vite manifest` | Build frontend absent ou obsolète | `npm.cmd run build` |

## 8.9 Checklist de mise en production

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` généré et sauvegardé.
- [ ] HTTPS forcé, HSTS, cookies `Secure`/`HttpOnly`/`SameSite=lax`, Redis protégé.
- [ ] `TRUSTED_PROXIES` limité aux IP réelles ; `CORS_ALLOWED_ORIGINS` explicite.
- [ ] MySQL 8.4 dédié, utilisateur least-privilege, sauvegarde chiffrée hors serveur.
- [ ] Restauration réelle exécutée et vérifiée sur un environnement de préproduction.
- [ ] `RESTO_ENFORCE_MFA=true` si la politique l’exige ; comptes sensibles inscrits.
- [ ] Tokens Sanctum expirables, révocation testée, aucun jeton partagé.
- [ ] Aucun compte démo, `RESTO_DEMO_SEED` absent ou `false`.
- [ ] `php artisan test --compact` vert sur MySQL, `pint`, `typecheck` et `build` verts.
- [ ] Sonde `/api/v1/health` branchée sur la supervision.
