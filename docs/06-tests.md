# 6. Stratégie de tests

La règle est simple : aucun module n’est considéré terminé sans tests sur les cas métier défavorables — chevauchement de tenants, stock insuffisant, double paiement, rejeu hors ligne, concurrence. Les tests ne servent pas seulement à vérifier le bon chemin.

## 6.1 État après la Phase 12

```text
Suite MySQL  : 244 tests / 2284 assertions (moteur de référence depuis la 30e migration)
Suite Phase 12 : 41 tests / 270 assertions sur MySQL 8.4.9
Suite inscription : 10 tests / 73 assertions sur MySQL 8.4.9
Migrations   : 34 migrations, migrate:fresh --seed, migrate:rollback --step=1 puis migrate verts
Restauration : 88 tables, 34 migrations, 3 utilisateurs vérifiés après resto:restore --force
Formatage    : vendor\bin\pint --format agent (--dirty indisponible : pas de dépôt Git)
Typecheck    : npm.cmd run typecheck
Build        : npm.cmd run build
```

Historique : après la Phase 6, la suite SQLite était à 111 tests / 1090 assertions et la suite MySQL à 111 tests / 1093 assertions. SQLite n’est plus le moteur de référence depuis la 30e migration (`ALTER TABLE ... ADD CONSTRAINT`).

### Commandes

```powershell
# SQLite :memory: (défaut phpunit.xml)
php artisan test --compact

# MySQL 8.4 — base de test dédiée
$env:DB_CONNECTION='mysql'
$env:DB_HOST='127.0.0.1'
$env:DB_PORT='3307'
$env:DB_DATABASE='resto_manager_test'
$env:DB_USERNAME='resto'
$env:DB_PASSWORD='resto_dev_secret'
php artisan test --compact

# Vérification des migrations (variables MySQL déjà définies ci-dessus)
php artisan migrate:fresh --seed --force --no-interaction
php artisan migrate:rollback --force --no-interaction --step=1
php artisan migrate --force --no-interaction
php artisan db:seed --force --no-interaction

# Front et style
npm.cmd run typecheck
npm.cmd run build
vendor\bin\pint --format agent

# Sauvegarde et restauration chiffrées (chemins Windows si les binaires ne sont pas dans le PATH)
$env:BACKUP_MYSQLDUMP='C:\Program Files\MySQL\MySQL Server 8.4\bin\mysqldump.exe'
$env:BACKUP_MYSQL='C:\Program Files\MySQL\MySQL Server 8.4\bin\mysql.exe'
$env:BACKUP_PASSPHRASE='phrase-de-test'
php artisan resto:backup --name=verification
php artisan resto:restore <fichier>.sql.enc --force
```

La base `resto_manager_test` doit exister ; elle est créée dans `docs/04-installation-windows.md`. Les variables d’environnement écrasent le `.env`, donc aucune modification du fichier n’est nécessaire.

## 6.2 Suite actuelle

| Fichier | Couverture |
| --- | --- |
| `tests/Feature/AuthenticationTest.php` | login valide/invalide, rate limiting, logout, compte suspendu, audit de connexion |
| `tests/Feature/RegistrationTest.php` | page et redirection guest, création atomique tenant/propriétaire/établissement/rôles, e-mail dupliqué, validation, champs privilégiés ignorés, isolation cross-tenant, rate limit et redirection MFA |
| `tests/Feature/AccessControlTest.php` | dashboard et pages 403 selon la permission, admin plateforme, état du diagnostic |
| `tests/Feature/TenantIsolationTest.php` | scope global, `bypass`, cross-tenant, immutabilité de `tenant_id`, FK composites |
| `tests/Feature/TenantSwitchTest.php` | switch tenant/établissement, reset du périmètre, refus d’un établissement non accessible |
| `tests/Feature/ApiTest.php` | `health` public, `me` protégé, membership suspendu exclu, Sanctum |
| `tests/Feature/SchemaTest.php` | tables socle, index uniques, FK composites, XOF, fuseau, limites de plans |
| `tests/Feature/PhaseTwoSchemaTest.php` | 59 tables, périmètre `tenant_id`, index et FK composites Phase 2, instantanés, seeder idempotent, stock négatif rejeté |
| `tests/Feature/ServiceExtensionSchemaTest.php` | 17 tables d’extension, 9 rôles, 46 permissions, unicité des séquences par tenant, historique des statuts, capacité de table négative rejetée |
| `tests/Feature/SettingsTest.php` | résolution établissement → entreprise → global, persistance et audit des 7 paramètres, refus d’une portée invalide, CRUD postes/imprimantes, isolation cross-tenant, permissions |
| `tests/Feature/DashboardIndicatorsTest.php` | indicateurs tables/tickets/stock réels, notifications par utilisateur, marquage « lu » audité et isolation, droits du caissier |
| `tests/Feature/CatalogTest.php` | catégories et slugs uniques par tenant, priorité des prix, historisation, audit, permissions, cross-tenant, vente passée non réécrite |
| `tests/Feature/RecipeTest.php` | versions, ingrédients, coût avec conversions, instantané immuable, date d’effet, non-rétroactivité, permissions et isolation |
| `tests/Feature/AvailabilityTest.php` | stock et réservation, `assertOrderable()`, recette active, conversion d’unités, dérogations et validité, service/non suivi, isolation, audit HTTP |
| `tests/Feature/PhaseSixSchemaTest.php` | 28e migration : variantes, idempotence, coûts, 5 uniques `(id, tenant_id)` et 14 `CHECK` sur les deux moteurs |
| `tests/Feature/StockMovementTest.php` | pièce justificative obligatoire, idempotence, stock négatif refusé, FIFO des lots et valorisation |
| `tests/Feature/InventoryTransferTest.php` | inventaire théorique/constaté, ajustement signé unique, expédition et réception partielle atomiques |
| `tests/Feature/PurchaseTest.php` | commande fournisseur, réceptions partielles, coût propagé au lot et quantité reçue bornée |
| `tests/Feature/StockConcurrencyTest.php` | deux débits MySQL concurrents du dernier article : un seul succès, solde à zéro, nettoyage `migrate:fresh` en `tearDown()` |
| `tests/Feature/PhaseSixHttpTest.php` | permissions des cinq écrans, isolation cross-tenant, validation HTTP, cycles métier complets et idempotence du seeder démo |
| `tests/Feature/AuditLogTest.php` | immuabilité du journal et métadonnées complètes |
| `tests/Feature/PhaseSevenSchemaTest.php`, `PhaseSevenHttpTest.php`, `TableServiceTest.php`, `OrderServiceTest.php` | plan de salle, capacité, commandes liées aux tables, réservation et division d’addition |
| `tests/Feature/PhaseEightSchemaTest.php`, `PhaseEightHttpTest.php`, `StationTicketServiceTest.php` | routage cuisine/bar, statuts de bons, temps écoulé et synchronisation des commandes |
| `tests/Feature/PhaseNineSchemaTest.php`, `PhaseNineHttpTest.php`, `PhaseNineCheckoutTest.php` | caisse, paiements mixtes, `pending` jamais encaissé, documents numérotés, vente immuable et remboursement compensatoire |
| `tests/Feature/PhaseTenSchemaTest.php`, `PhaseTenHttpTest.php`, `EmployeeServiceTest.php`, `AttendanceServiceTest.php`, `ReportServiceTest.php` | employés, pointage et corrections immuables, rapports tracés aux pièces |
| `tests/Feature/PhaseElevenSchemaTest.php`, `PhaseElevenNotificationTest.php`, `PhaseElevenSyncTest.php` | notifications dédupliquées, rejeu hors ligne idempotent et conflit `409` |
| `tests/Unit/BackupCryptoTest.php` | chiffrement/déchiffrement, phrase erronée, altération, format inconnu, sel/IV uniques |
| `tests/Feature/PhaseTwelveSchemaTest.php` | colonnes MFA, table des codes, sérialisation du secret, catalogue figé, valeurs par défaut sûres |
| `tests/Feature/MfaTest.php` | inscription TOTP avec mot de passe, challenge, code de récupération à usage unique, enforcement web/API, throttle, régénération TOTP + mot de passe, révocation des jetons |
| `tests/Feature/TokenApiTest.php` | création/liste/révocation depuis une session, portées, expiration, authentification par bearer, refus d’élévation et refus de gestion par bearer |
| `tests/Feature/SecurityTest.php` | en-têtes (dont `X-Powered-By` absent), HSTS hors production, hôtes étrangers, proxies configurés, limiteurs `api`/`sync` |
| `tests/Feature/PhaseTwelveConcurrencyTest.php` | séquences concurrentes distinctes, clôture caisse unique, rejeu hors ligne unique (MySQL) |
| `tests/Feature/ExampleTest.php` | redirection des visiteurs vers `/login` |
| `tests/Unit/ExampleTest.php` | squelette unitaire Laravel conservé |
| `tests/Concerns/BuildsTenantScenario.php` | deux tenants, rôles, établissements, owner/manager/caissier réutilisables |
| `tests/Concerns/BuildsServiceScenario.php` | complète le scénario avec zone, tables, poste et produit stocké pour les flux de service |

`BuildsTenantScenario` est la brique centrale : elle construit un scénario réaliste avec deux entreprises et un utilisateur membre des deux, ce qui rend les tests d’isolation significatifs au lieu de tester une base vide.

## 6.3 Conventions

- `RefreshDatabase` sur tous les tests Feature touchant à la base.
- `buildRestaurantScenario()` plutôt que de recréer à la main tenants/rôles.
- `tenantBypass()` uniquement pour la préparation de données ou les opérations système.
- Assertions lisibles en français dans les messages d’échec quand une contrainte manque.
- Un test par règle métier, pas un gros test « fourre-tout ».
- Les tests de permissions passent par de vraies requêtes HTTP, pas par des appels directs au modèle.
- Le formatage est appliqué avec `vendor\bin\pint --format agent` ; `--dirty` n’est pas disponible car le projet n’est pas un dépôt Git.

## 6.4 Tests à ajouter par phase

Le découpage en 12 phases fait foi ; les numéros de l’ancien découpage en 16 phases sont conservés uniquement comme généalogie des fichiers.

| Phase | Tests obligatoires avant validation |
| --- | --- |
| 1 — Analyse et schéma ✅ livré | 76 tables, migrations up/down, index uniques, FK composites, contraintes `CHECK`, compatibilité SQLite/MySQL |
| 2 — Installation ✅ livrée | versions verrouillées, base de test dédiée, migrations rejouées |
| 3 — Authentification et RBAC ✅ livrée | login, rate limiting, switchers, 9 rôles / 46 permissions, audit, isolation |
| 4 — Dashboard et paramètres ✅ livré | résolution établissement → entreprise → global, audit des écritures, permissions, isolation cross-tenant, indicateurs réels |
| 5 — Catalogue et recettes ✅ livré | 23 tests / 210 assertions : slug unique par tenant, priorité et historisation des prix, recette versionnée et instantané immuable, disponibilité calculée avec réservation, suppression refusée si utilisée, cross-tenant, permissions et audit |
| 6 — Stock et achats ✅ validé | 21 tests / 249 assertions sur MySQL : stock négatif rejeté sous concurrence, mouvement sans pièce refusé, idempotence, lots FIFO, valorisation, réception partielle et permissions HTTP |
| 7 — Tables et serveur ✅ validé | transitions d’état invalides, commande liée à une table, périmètre par établissement |
| 8 — Cuisine et bar ✅ validé | routing par produit, statuts de ticket, synchronisation des interfaces (13 tests / 130 assertions) |
| 9 — Caisse et paiements ✅ validé | panier vide, solde exact, session déjà ouverte, documents numérotés, vente immuable (15 tests / 174 assertions) |
| 10 — Employés et rapports ✅ validé | pointage, doublon d’employé, totaux traçables aux pièces (16 tests / 191 assertions) |
| 11 — Notifications et offline ✅ validé | UUID client, idempotence, rejeu ordonné, conflit `409`, stock inchangé (15 tests / 139 assertions) |
| 12 — Sécurité et déploiement ✅ techniquement terminé | concurrence (`lockForUpdate`), MFA, tokens, limiteurs, en-têtes, restauration réelle (41 tests / 270 assertions) |

## 6.5 Tests de concurrence

La Phase 6 fournit la première preuve réelle : `StockConcurrencyTest` désactive la transaction PHPUnit, crée un stock d’une unité, puis lance deux sous-processus `artisan tinker` qui débitent simultanément avec le même `StockMovementService`. Sur MySQL, un seul débit réussit, le solde final est à zéro et deux mouvements au total sont tracés : une entrée initiale `in` et la seule sortie `out` retenue. Le débit refusé n’est pas journalisé. Le test est skippé sur SQLite, qui ne fournit pas le même `SELECT ... FOR UPDATE`, et son `tearDown()` exécute `migrate:fresh` pour effacer les données commitées avant le reste de la suite.

La Phase 12 ajoute `PhaseTwelveConcurrencyTest` avec trois scénarios MySQL exécutés dans des sous-processus sur des données commitées : deux numéros de séquence simultanés doivent être distincts, deux clôtures de la même session caisse ne doivent donner qu’une seule écriture, et deux rejeux hors ligne avec la même clé ne doivent créer qu’une vente. Le premier scénario a révélé une race de première insertion dans `document_sequences` : la correction (`insertOrIgnore()` puis `lockForUpdate()`) a été apportée à `DocumentService::nextNumber()` et répercutée à `StationTicketService`.

Pour les phases antérieures : deux inventaires qui ajustent le même produit sont couverts par l’idempotence du service (Phase 6), et deux rejeux hors ligne par la contrainte `UNIQUE (tenant_id, idempotency_key)` (Phase 11). Les callbacks Mobile Money restent hors périmètre tant qu’aucun prestataire réel n’est intégré : aucun paiement n’est confirmé sans lui.

Ces tests utilisent des transactions réelles et des verrous (`lockForUpdate()`), exécutés **sur MySQL**, complétés par des tests d’idempotence. L’objectif n’est pas de « faire passer » le test en annotant avec `retry`, mais de prouver qu’il n’existe pas de fenêtre de corruption.

## 6.6 Définition de terminée

Un module est « terminé » uniquement si :

1. le bon chemin fonctionne dans le navigateur ;
2. les cas d’erreur affichent un message utile, pas une page blanche ;
3. les règles d’isolation et d’immuabilité ont un test qui échoue si on les retire ;
4. `php artisan test --compact`, `npm.cmd run typecheck`, `npm.cmd run build` et `vendor\bin\pint --format agent` sont verts ;
5. la suite est rejouée sur MySQL pour les parties transactionnelles ;
6. la documentation de la phase est mise à jour avant de demander validation.
