# 5. Sécurité et tenancy

Ce document décrit les protections réellement présentes après la Phase 12. Aucune mesure listée ici n’est décorative : chaque affirmation correspond à un middleware, une contrainte SQL, un test ou une configuration vérifiable.

## 5.1 Périmètre de confiance

- Le tenant et l’établissement actifs sont résolus **côté serveur** dans `ResolveTenant`, jamais acceptés depuis un paramètre de requête libre.
- Une requête métier sans tenant lève `TenantContextMissingException`.
- Le seul contournement est `TenantContext::bypass()`, volontaire, local à la requête, utilisé par les seeders et les tâches système.
- Les informations de connexion (IP, user-agent, `request_id`) sont horodatées dans `audit_logs`.

La Phase 12 a ajouté la MFA TOTP native, la gestion et la révocation des jetons Sanctum, les limiteurs HTTP et le chiffrement des sauvegardes. Le WAF reste hors périmètre : il est assuré par l’infrastructure (Nginx / reverse proxy), pas par l’application.

## 5.2 Authentification

| Contrôle | État | Détail |
| --- | --- | --- |
| Sessions Laravel | ✅ | Garde `web`, cookie `SameSite=lax`, `SESSION_ENCRYPT=false` en local |
| Login rate-limité | ✅ | `RESTO_LOGIN_MAX_ATTEMPTS=5`, `RESTO_LOGIN_DECAY=60` |
| Comptes suspendus | ✅ | Middleware `active` : déconnexion et 403 |
| Mot de passe démo | ⚠️ | Uniquement `local/testing` **et** `RESTO_DEMO_SEED=true` |
| Sanctum | ✅ | `/api/v1/me` protégé par `auth:sanctum` + `mfa` + `throttle:api` ; `/api/v1/health` public |
| MFA | ✅ | TOTP natif RFC 6238, secret chiffré, codes de récupération hachés à usage unique, challenge obligatoire si `RESTO_ENFORCE_MFA=true` ou compte déjà inscrit |
| Rotation tokens | ✅ | `GET/POST/DELETE /api/v1/tokens`, expiration 30 jours, portances limitées aux permissions, révocation immédiate auditée |

En production, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true` et HTTPS obligatoire sont déjà définis dans `.env.example`.

## 5.3 RBAC

- 46 permissions globales, stockées dans `permissions`, source unique `config/permissions.php`.
- 9 rôles copiés **par tenant** dans `roles` : `owner`, `manager`, `shift_supervisor`, `waiter`, `chef`, `bartender`, `cashier`, `stock_manager` (magasinier) et `accountant`.
- Affectation fine : `user_establishment_roles` = utilisateur · établissement · rôle, avec `tenant_id` dans la clé.
- `User::hasPermission($slug, $establishment)` tient compte de l’établissement courant.
- Le frontend reçoit les permissions pour masquer la navigation, mais **chaque route est revérifiée** par `permission:` dans `routes/web.php`.
- `owner` et `is_platform_admin` ont tous les droits, mais restent soumis au contexte tenant.
- `/system` exige `audit.view` : un gérant peut voir le diagnostic, un caissier non.

L’administration des rôles est disponible dans `/team` et chaque changement est journalisé. Le catalogue reste figé à 46 permissions / 9 rôles depuis l’extension initiale du catalogue RBAC (avant la Phase 6).

## 5.4 Isolation multi-tenant

Trois niveaux de défense :

1. **Applicatif** : `BelongsToTenant` applique un scope global, remplit `tenant_id` à la création et interdit sa modification.
2. **Base de données** : index uniques par tenant et clés étrangères composites incluant `tenant_id`.
3. **Contexte** : `TenantContext` est `scoped`, donc remis à zéro entre requêtes, y compris sous Octane.

Exemple de contrainte déjà testée :

```php
// user_establishment_roles
FOREIGN KEY (user_id, tenant_id)          -> tenant_users(user_id, tenant_id)
FOREIGN KEY (establishment_id, tenant_id) -> establishments(id, tenant_id)
FOREIGN KEY (role_id, tenant_id)          -> roles(id, tenant_id)
```

Un SQL direct ne peut donc pas affecter un rôle d’une autre entreprise à un utilisateur local.

Règles pour les prochaines phases :

- Toute nouvelle table métier commence par `tenant_id`.
- Toute jointure sensible inclut `tenant_id` dans sa clé primaire/composite et dans ses FK.
- Aucune requête `withoutGlobalScope(TenantScope::class)` hors `bypass()` explicite et testé.
- Un changement d’établissement vérifie `canAccessEstablishment()` côté serveur avant écriture en session.

## 5.5 Journal d’audit

`AuditLogger` enregistre :

- acteur (`user_id`, `actor_name`) ;
- action et description ;
- sujet (`auditable_type`, `auditable_id`) ;
- anciennes/nouvelles valeurs et métadonnées JSON ;
- IP, user-agent, `request_id` UUID ;
- `tenant_id` quand il est connu (nullable pour le login, avant résolution du tenant).

Le modèle `AuditLog` interdit `update()` et `delete()` : le journal est **append-only**. Les événements déjà journalisés : succès/échec de connexion, déconnexion, changement de tenant, changement d’établissement.

Sont également journalisés : création/modification d’établissement, invitation, suspension, changement de rôle, changement de prix, validation/remboursement de vente, ouverture/clôture de caisse, échecs de connexion, événements MFA, création/révocation de jetons et conflits de synchronisation. Les mots de passe et secrets ne sont jamais journalisés.

## 5.6 En-têtes et transport

`SecurityHeaders` applique sur toutes les réponses web :

- `X-Content-Type-Options: nosniff`
- `X-Frame-Options: SAMEORIGIN`
- `Referrer-Policy: strict-origin-when-cross-origin`
- `Permissions-Policy: camera=(), microphone=(), geolocation=()`
- `Cross-Origin-Opener-Policy: same-origin`
- `Strict-Transport-Security: max-age=31536000; includeSubDomains` uniquement en HTTPS + production

Les proxies de confiance viennent exclusivement de `TRUSTED_PROXIES` (liste séparée par des virgules). Aucun repli `*` n’est autorisé : une liste vide signifie aucun proxy de confiance. Cela évite le spoofing de `X-Forwarded-For` par un client direct.

## 5.7 Données sensibles et secrets

- `.env` n’est pas versionné ; `.env.example` contient des valeurs de production factices (`change-me`).
- Les mots de passe sont hachés avec `Hash::make()` (Bcrypt, `BCRYPT_ROUNDS=12` en prod).
- Aucune donnée de démonstration n’est créée en production : `DemoTenantSeeder` vérifie l’environnement **et** `RESTO_DEMO_SEED`.
- `APP_DEBUG=false` en production. En local, `APP_DEBUG=true` explique l’état « À surveiller » du diagnostic `/system`.
- Les pièces jointes utiliseront S3 en production ; en dev, `FILESYSTEM_DISK=local`.
- Ne jamais journaliser de mot de passe, token, numéro de carte ou donnée de paiement Mobile Money. Les métadonnées d’audit doivent rester des identifiants, pas des secrets.

## 5.8 Intégrité financière et hors ligne

Règles verrouillées pour les phases métier :

- Montants en entiers mineurs ou `DECIMAL`, jamais `FLOAT`.
- Stock négatif interdit par contrainte SQL **et** vérification applicative.
- Vente validée non supprimable ; remboursement = écriture compensatoire.
- Paiement Mobile Money `pending` tant que le prestataire n’a pas répondu : il n’entre pas dans le total encaissé.
- Chaque vente hors ligne porte un UUID client et une clé d’idempotence `UNIQUE (tenant_id, idempotency_key)`.
- À la resynchronisation, prix, stock, droits et date sont **revérifiés côté serveur** ; un conflit de stock rejette la vente au lieu de créer du négatif.
- Instantanés (prix, recette, établissement) copiés dans les pièces : aucune réécriture rétroactive.

## 5.9 Durcissement Phase 12

- **MFA native** : secret TOTP RFC 6238 chiffré dans `users.mfa_secret` et masqué dans la sérialisation du modèle ; codes de récupération hachés dans `mfa_recovery_codes`, à usage unique. Fenêtre ±1 période de 30 s. L’inscription exige le mot de passe et un TOTP ; la régénération des codes exige un TOTP actuel et le mot de passe. `RESTO_ENFORCE_MFA=true` est évalué dans **tous** les environnements (défaut `false`) et impose la MFA aux propriétaires et administrateurs plateforme ; un compte déjà inscrit reste toujours challengé. Activer ou désactiver la MFA révoque les jetons existants.
- **Middleware `mfa`** : appliqué aux pages web et aux routes API ; redirige vers `/mfa/setup` ou `/mfa/challenge` sur les requêtes web, renvoie `403 { mfa_required: true }` sur les requêtes JSON. Routes MFA protégées par le limiteur `mfa` (5/min).
- **Jetons Sanctum** : `GET/POST/DELETE /api/v1/tokens` est réservé à une session web de première partie MFA-vérifiée ; un bearer token ne peut ni créer ni révoquer de jeton. Les portées demandées sont intersectées avec les permissions réelles du titulaire, avec ajout du marqueur interne `mfa-verified` ; `POST /api/v1/sync/sales` exige `sales.create` pour un bearer token. Expiration à 30 jours ; création et révocation journalisées. Aucun token n’est renvoyé lors de la liste.
- **Limiteurs** : `api` (120/min par utilisateur ou IP), `sync` (30/min par utilisateur et tenant), `mfa` (5/min), `login` (5/min par e-mail/IP). `api`, `sync` et `mfa` sont enregistrés dans `AppServiceProvider::boot()` et non dans `bootstrap/app.php`, car la façade `RateLimiter` y est indisponible au démarrage ; `login` est appliqué dans `LoginRequest`.
- **En-têtes** : appliqués globalement par `SecurityHeaders` (`X-Powered-By` retiré), HSTS seulement en HTTPS + production. `TrustConfiguredProxies` lit `TRUSTED_PROXIES` depuis la configuration à chaque requête, sans repli `*`, et rejette les hôtes non autorisés en `400` ; `CORS_ALLOWED_ORIGINS` doit être explicite en production.
- **Sauvegardes** : `resto:backup` exporte MySQL en `--single-transaction` puis chiffre avec `BackupCrypto` (AES-256-CBC, PBKDF2-SHA256 100 000 itérations, HMAC-SHA256, checksum SHA-256) sans binaire `openssl` externe. Le fichier est chmodé `0600` et l’enveloppe contient une empreinte HMAC-covered des lignes par table (`resto-table-counts:v1`). `resto:restore` vérifie le HMAC avant toute suppression, crée une sauvegarde de sécurité `pre-restore-*`, contrôle tables/migrations/utilisateurs puis compare les lignes table par table, et valide le confinement du chemin. Une phrase erronée n’efface rien.
- **Concurrence** : 3 tests MySQL prouvent que deux séquences simultanées émettent des numéros distincts (`insertOrIgnore()` puis `lockForUpdate()` dans `DocumentService::nextNumber()`), qu’une seule clôture de caisse concurrente aboutit et qu’un double rejeu hors ligne ne crée qu’une vente.
- **Catalogue figé** : aucun slug ajouté en Phase 12 ; vérifié par test (46 permissions / 9 rôles, aucun `mfa.*` ni `token.*`). Suite dédiée **41 tests / 270 assertions** ; suite complète **234 tests / 2211 assertions** sur MySQL 8.4.9.

Voir le runbook (`docs/08-runbook.md`) pour les opérations d’exploitation et le guide utilisateur (`docs/09-guide-utilisateur.md`) pour les gestes quotidiens.

## 5.10 Checklist avant production

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` unique et sauvegardé.
- [ ] HTTPS forcé, HSTS actif, cookies `Secure` + `HttpOnly` + `SameSite`.
- [ ] `TRUSTED_PROXIES` limité aux IP réelles du proxy, jamais `*`.
- [ ] MySQL 8.4 avec utilisateur dédié, sauvegardes chiffrées **et restauration réellement exécutée** sur un environnement de préproduction.
- [ ] Redis avec mot de passe, cache/session/queue basculés dessus.
- [ ] S3 bucket privé, politiques least-privilege, lifecycle des logs.
- [ ] `RESTO_ENFORCE_MFA=true` si la politique l’exige ; comptes `owner`/plateforme inscrits et codes de récupération conservés hors ligne.
- [ ] Tokens Sanctum avec expiration, portées minimales et révocation testée.
- [ ] Limiteurs `api`/`sync`/`mfa`/`login` calibrés pour la charge réelle.
- [ ] Journal d’audit externalisé (lecture seule) avec rétention définie.
- [ ] Tests d’isolation et de concurrence rejoués sur MySQL, pas seulement SQLite.
- [ ] Aucun compte démo ni donnée fictive en base de production.
- [ ] Plan de rollback documenté pour chaque migration (`docs/08-runbook.md`).
