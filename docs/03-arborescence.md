# 3. Arborescence du projet

Cette arborescence décrit l’état réel après la Phase 1. Les dossiers de domaines métier (`Domain\...`) ne seront créés qu’à l’ouverture de la phase correspondante, pour ne pas introduire de code vide.

```text
resto-manager/
├── app/
│   ├── Enums/                         # EstablishmentType, MembershipStatus, TenantStatus, UserStatus
│   ├── Exceptions/                    # CrossTenantAccessException, TenantContextMissingException
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── Api/                   # HealthController, MeController
│   │   │   ├── Auth/                  # LoginController
│   │   │   ├── DashboardController.php
│   │   │   ├── EstablishmentController.php
│   │   │   ├── EstablishmentSwitchController.php
│   │   │   ├── SystemController.php
│   │   │   ├── TeamController.php
│   │   │   └── TenantSwitchController.php
│   │   ├── Middleware/                # active, tenant, permission, SecurityHeaders, HandleInertiaRequests
│   │   └── Requests/Auth/             # LoginRequest
│   ├── Models/
│   │   ├── Concerns/BelongsToTenant.php
│   │   ├── AuditLog.php               # append-only
│   │   ├── Establishment.php
│   │   ├── Permission.php
│   │   ├── Role.php
│   │   ├── Tenant.php
│   │   ├── TenantUser.php
│   │   ├── User.php
│   │   └── UserEstablishmentRole.php
│   ├── Providers/AppServiceProvider.php
│   └── Support/
│       ├── Audit/AuditLogger.php
│       ├── Health/SystemHealth.php
│       └── Tenancy/TenantContext.php + TenantScope.php
├── bootstrap/
│   ├── app.php                        # middlewares, aliases, proxies, rendu JSON des erreurs API
│   └── providers.php
├── config/
│   ├── permissions.php                # 46 permissions
│   ├── roles.php                      # 9 rôles par tenant
│   ├── resto.php                      # devise, fuseau, plans, offline, sécurité
│   └── ...                            # config Laravel standard
├── database/
│   ├── factories/                     # Tenant, Establishment, User, rôles, membership
│   ├── migrations/                    # socle Phase 1
│   ├── seeders/
│   │   ├── PermissionSeeder.php
│   │   ├── DemoTenantSeeder.php       # local/testing + RESTO_DEMO_SEED seulement
│   │   └── DatabaseSeeder.php
│   └── database.sqlite                # fichier SQLite présent mais non utilisé par défaut en local
├── docs/
│   ├── 01-architecture.md
│   ├── 02-schema-corrections.md
│   ├── 03-arborescence.md
│   ├── 04-installation-windows.md
│   ├── 05-securite.md
│   ├── 06-tests.md
│   └── 07-roadmap.md
├── public/
│   └── build/                         # généré par npm run build (non à éditer)
├── resources/
│   ├── css/app.css                    # Tailwind 4 + thème clair/sombre
│   ├── js/
│   │   ├── app.ts                     # résolution des pages depuis resources/js/pages
│   │   ├── components/                # AppButton, AppCard, AppInput, StatCard, etc.
│   │   ├── composables/               # usePermissions, useTheme
│   │   ├── layouts/                   # AppLayout, AuthLayout, ErrorLayout
│   │   ├── pages/                     # minuscules volontairement
│   │   │   ├── Auth/Login.vue
│   │   │   ├── Dashboard.vue
│   │   │   ├── Errors/Error.vue
│   │   │   ├── Establishments/Index.vue
│   │   │   ├── System/Index.vue
│   │   │   └── Team/Index.vue
│   │   ├── lib/utils.ts
│   │   └── types/index.ts
│   └── views/app.blade.php            # document HTML montant Inertia
├── routes/
│   ├── api.php                        # /api/v1/health, /api/v1/me
│   ├── console.php
│   └── web.php                        # pages protégées par permission:
├── scripts/
│   ├── windows/setup.ps1
│   ├── windows/dev.ps1
│   ├── linux/setup.sh
│   └── linux/dev.sh
├── tests/
│   ├── Concerns/BuildsTenantScenario.php
│   ├── Feature/                       # auth, permissions, isolation, switches, API, schéma, audit
│   ├── Unit/
│   └── TestCase.php
├── .env.example                       # configuration production (MySQL/Redis/S3)
├── docker-compose.dev.yml             #.stack optionnelle, non validée localement
├── Dockerfile.dev                     # image PHP 8.4 CLI pour la stack Docker
├── .dockerignore
├── composer.json / composer.lock
├── package.json / package-lock.json
├── phpunit.xml                        # SQLite :memory: par défaut
├── tsconfig.json                      # chemins ./resources/js/*
└── vite.config.ts
```

## Conventions importantes

- **Ne pas renommer** `resources/js/pages` en `resources/js/Pages` : `app.ts` utilise `import.meta.glob` avec ce chemin exact.
- Les pages Inertia sont rendues côté serveur ; les routes sensibles sont protégées dans `routes/web.php`, pas seulement dans l’UI.
- `public/build` est un artefact : toujours régénéré avec `npm.cmd run build`, jamais édité à la main.
- `.env` reste local et n’est pas versionné ; seul `.env.example` est maintenu.
- Les scripts Windows/Linux sont idempotents : ils peuvent être relancés sans casser la configuration locale.
- `docker-compose.dev.yml` est une commodité optionnelle. Docker n’étant pas installé sur la machine de développement, il n’a pas été exécuté ici ; la voie validée reste les scripts natifs.

## Où placer les prochaines phases

| Domaine | Backend attendu | Frontend attendu |
| --- | --- | --- |
| Catalogue | `app/Models/Catalog/*`, `database/migrations/*catalog*` | `resources/js/pages/Catalog/*` |
| Stocks | `app/Models/Stocks/*`, migrations `stocks_*` | `resources/js/pages/Stocks/*` |
| Ventes/Caisse | `app/Models/Sales/*`, `app/Models/Cash/*` | `resources/js/pages/Sales/*`, `resources/js/pages/Cash/*` |
| PWA | `app/Support/Sync/*`, `routes/api.php` versionné | `public/sw.js`, `resources/js/offline/*` |

Aucun de ces dossiers n’est créé tant que la phase correspondante n’est pas validée.
