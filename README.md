# Resto Manager

SaaS multi-entreprises de gestion de restaurants, maquis, bars, lounges et fast-foods.

**État : phases 1 à 12 validées** — socle multi-tenant, authentification et inscription libre, RBAC (9 rôles / 46 permissions), audit, diagnostic, navigation, isolation des données, paramètres établissement/entreprise, indicateurs opérationnels et notifications, catalogue, prix historisés, recettes versionnées, disponibilité calculée, stocks signés/idempotents, lots FIFO, inventaires, transferts, fournisseurs et achats valorisés, plan de salle, commandes, réservation de stock et division d’addition, interfaces cuisine et bar avec routage par produit et temps écoulé calculé côté serveur, caisse, paiements mixtes, documents numérotés et remboursements compensatoires, dossiers employés, pointage et corrections conservées comme pièces, rapports reconstruits depuis pièces horodatées puis matérialisés en PDF, notifications in-app dédupliquées, PWA avec synchronisation hors ligne idempotente, MFA TOTP, jetons Sanctum gérables et sauvegardes MySQL chiffrées avec restauration vérifiée. 80 tables métier et 34 migrations. Aucun nouveau slug de permission ajouté en phases 6 à 12.

## Stack

| Couche | Choix |
| --- | --- |
| Backend | Laravel 13 / PHP 8.4 |
| Frontend | Vue 3, TypeScript, Inertia 3, Tailwind 4, Lucide |
| Données | MySQL 8.4 (local : port 3307), Redis en production |
| Auth | Sessions Laravel + Sanctum (API) |
| PWA | active depuis la Phase 11 : manifeste, Service Worker et IndexedDB écrits à la main, sans dépendance ajoutée |
| Hébergement cible | Nginx / Linux, stockage S3 |

## Démarrage rapide (Windows)

```powershell
# 1. recharge le PATH si PHP/Composer viennent d’être installés
$env:Path = [System.Environment]::GetEnvironmentVariable('Path','Machine') + ';' + [System.Environment]::GetEnvironmentVariable('Path','User')

cd "C:\Users\BOSS\Documents\Projet par défaut\resto-manager"

# 2. dépendances
composer install
npm.cmd install

# 3. environnement local
Copy-Item .env.example .env   # puis ajuster DB_*/APP_URL si besoin
php artisan key:generate
php artisan migrate --seed

# 4. build puis serveurs
npm.cmd run build
php artisan serve --host=127.0.0.1 --port=8100
npm.cmd run dev
```

Scripts disponibles :

| Plateforme | Installation | Lancement |
| --- | --- | --- |
| Windows | [`scripts/windows/setup.ps1`](scripts/windows/setup.ps1) | [`scripts/windows/dev.ps1`](scripts/windows/dev.ps1) |
| Linux | [`scripts/linux/setup.sh`](scripts/linux/setup.sh) | [`scripts/linux/dev.sh`](scripts/linux/dev.sh) |
| Docker (optionnel, non validé localement) | `docker compose -f docker-compose.dev.yml up --build` | idem |

Sur Linux, rendre les scripts exécutables une fois : `chmod +x scripts/linux/*.sh`.

> Sur cette machine, le port 8000 est déjà occupé par un autre service : utiliser le port **8100**.

### Comptes de démonstration locaux

Mot de passe commun : `Demo1234!`

| Rôle | E-mail | Périmètre |
| --- | --- | --- |
| Propriétaire | `owner@resto.test` | 2 établissements, toutes permissions |
| Gérant | `manager@resto.test` | 2 établissements, pilotage complet |
| Caissier | `cashier@resto.test` | Plateau uniquement, sans administration |

Ces comptes ne sont créés que si `RESTO_DEMO_SEED=true` et uniquement en environnement `local` ou `testing`.

### Inscription libre

Depuis `/login`, le bouton **S’inscrire** ouvre `/register`. Le formulaire demande le nom complet, le nom de l’entreprise, l’e-mail et un mot de passe confirmé d’au moins 8 caractères. La création est atomique : un tenant en essai de 14 jours (`starter`), un établissement initial `PRINC-001`, un compte propriétaire actif, les 9 rôles figés et l’audit `auth.register`. Aucun champ privilégié du payload n’est accepté. La redirection mène au tableau de bord, ou à `/mfa/setup` si `RESTO_ENFORCE_MFA=true`. Le limiteur `registration` autorise 3 tentatives par minute et par e-mail/IP (`RESTO_REGISTER_MAX_ATTEMPTS` / `RESTO_REGISTER_DECAY`).

## Vérifications

```powershell
npm.cmd run typecheck
npm.cmd run build
php artisan test --compact
vendor\bin\pint --format agent
```

Résultats obtenus après correction de l’audit Phase 12 et ajout de l’inscription libre : suite dédiée **41 tests / 270 assertions** pour la Phase 12 et **10 tests / 73 assertions** pour l’inscription ; suite complète **244 tests / 2284 assertions** sur MySQL 8.4.9. MySQL est le moteur de référence de la suite complète depuis la 30e migration (`ALTER TABLE ... ADD CONSTRAINT`, non supporté par SQLite). Les **34 migrations** passent en `migrate:fresh --seed`, `migrate:rollback --step=1` puis `migrate`. Le schéma compte **80 tables métier** (88 tables au total). Le jeu démo local est idempotent, y compris ses notifications et événements de synchronisation, et ne s’exécute qu’en `local`/`testing` avec `RESTO_DEMO_SEED=true`. `pint`, `typecheck` et `build` sont verts. La suite est rejouée avec le binaire PHP **8.4.28** local, conforme à la version verrouillée par la stack ; les gates de concurrence passent également sous cette version.

## Documentation

- [Décisions d’architecture](docs/01-architecture.md)
- [Schéma complet, corrections, référentiels et extension (80 tables)](docs/02-schema-corrections.md)
- [Arborescence du projet](docs/03-arborescence.md)
- [Installation Windows](docs/04-installation-windows.md)
- [Sécurité et tenancy](docs/05-securite.md)
- [Stratégie de tests](docs/06-tests.md)
- [Roadmap 12 phases](docs/07-roadmap.md)
- [Runbook d’exploitation (sauvegardes, restauration, incidents)](docs/08-runbook.md)
- [Guide utilisateur](docs/09-guide-utilisateur.md)

## Socle — ce qui est réellement livré (ex-Phase 1 / phases 2-3 du nouveau découpage)

- Connexion/déconnexion avec rate limiting et audit des succès.
- Résolution serveur du tenant et de l’établissement actif, switchers fonctionnels.
- RBAC par établissement, permissions contrôlées côté serveur sur chaque page.
- Tableau de bord avec statistiques SQL réelles, pas de données simulées.
- Pages Établissements, Équipe & rôles, Diagnostic système.
- API `GET /api/v1/health` (public) et `GET /api/v1/me` (Sanctum).
- Scope global `tenant_id`, clés composites anti-cross-tenant, `tenant_id` immuable.
- Journal d’audit immuable (interdictions d’update/delete au modèle).
- Design responsive clair/sombre avec états vides, chargement et erreurs 403.

## Schéma et référentiels (ex-Phase 2)

- 59 tables métier : 12 tables du socle + 47 nouvelles réparties dans 12 migrations de domaine.
- 16 contraintes `CHECK` dans une migration séparée, réversible sur SQLite et MySQL.
- `tenant_id` sur toutes les tables métier isolées ; référentiels globaux partagés sans `tenant_id`.
- FK composites `(id, tenant_id)`, UNIQUE métier, index `(tenant_id, created_at)` et instantanés historiques.
- `role_permissions` isolé par `tenant_id` ; `audit_logs` garde un `tenant_id` nullable avant résolution de la connexion.
- Référentiels réels et idempotents : XOF, EUR→XOF BCEAO, fuseau `Africa/Abidjan`, unités, TVA CI 18 %/9 %, plans.
- Rollback complet vérifié sur SQLite et MySQL ; aucun modèle, contrôleur ou écran ajouté pour les 47 tables.

## Extension du schéma (cahier des charges à 12 phases)

- 17 tables supplémentaires : zones et tables de service, affectations et historique des statuts, postes cuisine/bar, tickets de poste, documents et séquences, imprimantes et files d’impression, notifications et préférences, allocations de paiement.
- 5 contraintes `CHECK` supplémentaires, réversibles sur SQLite et MySQL.
- RBAC étendu : 46 permissions et 9 rôles, dont les 8 profils opérationnels demandés.
- Polling Inertia v3 retenu en Phase 7 et confirmé en Phase 8 (`usePoll` 5 s, requêtes `rest`, pause en arrière-plan) : aucune dépendance WebSocket installée.
- Les intégrations Mobile Money et carte bancaire restent `pending` tant qu’aucun prestataire réel n’a confirmé le paiement.

La liste complète des tables, corrections, décisions et correspondances de phases est dans `docs/02-schema-corrections.md` et `docs/07-roadmap.md`.

## Phase 4 — tableau de bord et paramètres

- Paramètres résolus côté serveur selon la chaîne **établissement → entreprise → global** : devise, fuseau, langue, impression automatique cuisine/bar/ticket, largeur de papier.
- Devise, fuseau et langue restent écrits dans les colonnes natives des modèles : une seule source de vérité, aucune table dupliquée.
- Écran `/settings` : 7 paramètres modifiables avec portée explicite, CRUD des postes de préparation et des imprimantes, filtré par `tenant_id` et établissement actif.
- Chaque modification est audité (`settings.updated`, `station.created/updated`, `printer.created/updated`, `notification.read`) et visible dans l’activité récente.
- Tableau de bord : tables libres, tickets de poste ouverts, ruptures de stock et notifications réelles de l’utilisateur avec marquage « lu » isolé par tenant.
- Permissions dédiées : `settings.manage`, `printers.manage`, `notifications.view` ; le caissier voit ses notifications mais aucun lien d’administration.
- Aucune nouvelle table ni dépendance ajoutée en Phase 4.

## Phase 5 — catalogue, prix, recettes et disponibilité

- Migration `2026_11_26_194408_add_phase_five_catalog_rules` : `recipe_snapshots`, `product_availability_overrides`, clé déterministe `product_prices.price_scope_key`, FK `sale_items.recipe_snapshot_id` et 5 contraintes `CHECK` réversibles sur SQLite et MySQL. Total : **78 tables métier**.
- Services métier sans nouveaux modèles Eloquent : `PriceService`, `AvailabilityService`, `RecipeService`, `UnitConversionService` et `CatalogKeys`, tous avec filtrage `tenant_id`.
- Prix résolus côté serveur : **variante exacte > produit**, **établissement exact > entreprise**, puis date d’effet décroissante. Aucun prix historique n’est réécrit ; les `NULL` SQL sont explicitement gérés par `whereNull()` et des clés de portée déterministes.
- Recettes versionnées : une seule version active, publication avec date d’effet, coût calculé via les conversions d’unités, instantané immuable dans `recipe_snapshots` (`ingredients_hash` SHA-256). Une vente passée garde sa référence à l’instantané.
- Disponibilité calculée : **dérogation du gérant > produit service > recette active > stock direct**, avec prise en compte des quantités réservées et du garde-fou `assertOrderable()`. Les dérogations sont validées dans le temps et priorisées par variante puis établissement.
- Écrans Inertia `/catalog` et `/recettes` : CRUD complet avec audit, filtrage par tenant/établissement actif, attachement des produits aux postes via `product_stations`, permissions `catalog.view/manage` et `recipes.view/manage`.
- Jeu démo local enrichi de façon idempotente : catégories, produits, variante, poste, prix historisés, stocks, recette publiée et instantané. Aucune donnée fictive en production.
- Suite Phase 5 : **23 tests / 210 assertions** (`CatalogTest`, `RecipeTest`, `AvailabilityTest`) couvrant prix, historisation, non-rétroactivité, conversions, dérogations, permissions, cross-tenant et réservation de stock. Suite complète : **90 tests / 844 assertions**.
- Navigation navigateur vérifiée avec `manager@resto.test` sur `/catalog` et `/recettes` : rendu réel des données démo et aucune erreur console.

## Phase 6 — stocks, inventaires, transferts et achats

- Migration `2026_11_26_212515_add_phase_six_stock_rules.php` : `stock_levels.variant_key` backfillée par `COALESCE(CAST(variant_id AS CHAR), '')`, unicité élargie `(tenant_id, establishment_id, product_id, unit_id, variant_key)`, `stock_movements.idempotency_key` unique par tenant, colonnes de coût, **5 uniques `(id, tenant_id)`** et **14 `CHECK`**. Aucune table ajoutée : total inchangé à **78 tables métier**, **28 migrations**.
- Services métier sans nouveaux modèles Eloquent : `StockMovementService`, `StockValuationService`, `InventoryService`, `TransferService`, `PurchaseService` et `InsufficientStockException`. Écritures signées (entrée positive, sortie négative), `DB::transaction()` + `lockForUpdate()`, lots FIFO par `received_at` puis `id`, valorisation FIFO avec repli sur `product_prices.cost_minor`, écritures compensatoires sans réécriture du passé.
- Chaque mouvement exige `source_type`, `source_id` et `reference`, validés dans le service **et** par un `CHECK` SQL. Une clé d’idempotence dérivée du contexte et de la pièce empêche le double mouvement, y compris lors d’un rejeu du jeu démo.
- 18 routes nommées et 5 écrans Inertia (`/stocks`, `/inventories`, `/transfers`, `/suppliers`, `/purchases`) protégés par les permissions déjà existantes : consultation par `stocks.view` / `suppliers.view` / `purchases.view`, écritures par `stocks.adjust` / `inventories.manage` / `transfers.manage` / `suppliers.manage` / `purchases.manage`. Aucun nouveau slug : **46 permissions / 9 rôles** restent figés.
- Jeu démo Phase 6 idempotent par références et clés fixes : fournisseur, mouvements justificatifs, lots, commande et réception partielle, avec restauration explicite des quantités et coûts. Aucune donnée fictive en production.
- Gate : `StockConcurrencyTest` prouve sur MySQL que deux débits concurrents du dernier article ne consomment qu’une seule unité ; son nettoyage explicite (`migrate:fresh` en `tearDown()`) évite toute pollution de la suite. Suite Phase 6 dédiée : **21 tests / 249 assertions** sur MySQL, une skippée sur SQLite (verrous non testés).
- Navigation navigateur vérifiée avec `manager@resto.test` sur les cinq écrans : rendu réel des données démo, navigation « Exploitation » visible et aucune erreur console.
- Validation utilisateur reçue le 26 novembre 2026 : « Valider et continuer ». La Phase 6 est close ; la Phase 7 est ouverte.

## Phase 7 — tables, commandes et interface serveur ✅ validée

- Migration `2026_11_26_220000_add_phase_seven_service_rules.php` : `orders.assigned_server_id`, `stock_reserved_at`, `stock_reservation_details`, `order_items.unit_id`, `recipe_version_id`, `recipe_snapshot_id`, `sale_items.order_item_id`, 7 `CHECK` de statuts, FK composite `(zone_id, establishment_id, tenant_id)` sur `dining_tables` et generated column unique `table_assignments_active_table_unique` (`VIRTUAL` sur SQLite, `STORED` sur MySQL). Aucune table ajoutée : **78 tables métier**, **29 migrations**.
- Services `OrderService` et `TableService` dans `app/Support/Service/`, contrôleurs `OrderController`/`TableController` et routes `/tables`, `/orders` : filtrage `tenant_id`/`establishment_id`, validation, `abort(404)` cross-tenant et cross-établissement, mapping des erreurs métier. Aucun nouveau slug : **46 permissions / 9 rôles** inchangés.
- Écrans Inertia `Tables/Index.vue` et `Orders/Index.vue` avec `usePoll(5000, () => ({ only: [...] }), { mode: 'rest', background: 'pause' })` : plan de salle par zone, création et envoi de commande, transitions de statut, changement de serveur, instructions par ligne et division d’addition. Aucun WebSocket installé.
- Vocabulaire figé : commandes `pending`, `sent`, `preparing`, `ready`, `awaiting_payment`, `served`, `cancelled` ; tables `free`, `awaiting_order`, `preparing`, `awaiting_payment`, `dirty`, `cleaning` ; lignes et tickets `pending`, `preparing`, `ready`, `served`, `cancelled`.
- Réservation atomique de stock à l’envoi en cuisine via `StockMovementService::reserve()`, détails figés dans `orders.stock_reservation_details` ; libération à l’annulation. La consommation reste différée jusqu’à la validation vente (Phase 9). Division d’addition en une vente `draft` par part, chaque `sale_items.order_item_id` traçant la ligne d’origine.
- Historique systématique dans `order_status_history` et audit `AuditLogger` pour création, transitions, réservation/libération, serveur, instructions, split et affectations de tables.
- Jeu démo local idempotent ciblant `Le Baobab — Plateau` : zones `SALLE-DEMO`/`TERRASSE-DEMO`, tables `T01`…`T06`, groupe, commande `CMD-DEMO-0001`, lignes, transitions et ticket ; seule `T01` porte `current_order_id` pour éviter une duplication dans `/orders`. Aucune donnée fictive en production.
- Gate vérifié : suite dédiée **17 tests / 170 assertions** ; suite complète **134 tests / 133 réussis / 1 skippée / 1304 assertions** sur SQLite `:memory:` et **134 tests / 134 réussis / 1307 assertions** sur MySQL 8.4.9. `migrate:fresh`, `migrate:rollback --step=1`, `migrate`, deux rejeux du seeder, `pint`, `typecheck` et `build` verts.
- Navigation navigateur vérifiée avec `owner@resto.test`, `manager@resto.test` et `cashier@resto.test` sur `/tables` et `/orders` : menu « Service » présent, données démo visibles dans Plateau, absentes de Cocody, aucune erreur console.
- Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 7 est close ; la Phase 8 (interfaces cuisine et bar) est ouverte.

## Phase 8 — Interfaces cuisine et bar ✅ validée

- Migration `2026_11_27_120000_add_phase_eight_preparation_rules.php` : contraintes `CHECK` sur les statuts et la chronologie des bons, index `(tenant_id, order_id)`. Aucune table ajoutée : **78 tables métier**, **30 migrations**.
- `StationTicketService` : `station_tickets` est la source de vérité des écrans de préparation, routage par `product_stations` + `preparation_stations` actives du tenant/établissement, repli sur le premier poste `kitchen`, un bon par poste et par commande, numérotation `BON` via `document_sequences`.
- Statuts figés : `new`, `pending`, `preparing`, `ready`, `handed`, `cancelled`. Le temps écoulé est calculé côté serveur depuis `received_at` jusqu’à `ready_at`/`handed_at`/maintenant. Les transitions sont auditées ; le miroir `kitchen_tickets` n’est mis à jour que pour les bons `kitchen` et aucun statut de commande n’est forcé.
- Contrôleur `PreparationController`, routes `/kitchen` et `/bar` sous `kitchen.manage` / `bar.manage`, navigation ajoutée et polling `usePoll(5000, () => ({ only: [...] }), { mode: 'rest', background: 'pause' })` : aucun WebSocket. `/orders` expose également les bons au serveur et au gérant.
- Jeu démo local idempotent ciblant `Le Baobab — Plateau` : poste `BAR`, liaison café → bar, deux bons aux horodatages relatifs, items et séquence `BON`. Aucune donnée fictive en production.
- Gate : suite dédiée **13 tests / 130 assertions** ; suite complète **147 tests / 1437 assertions** sur MySQL 8.4.9. `migrate:fresh --seed`, rollback puis `migrate`, deux rejeux du seeder, `pint`, `typecheck` et `build` verts.
- Navigation navigateur vérifiée avec `manager@resto.test` sur `/kitchen`, `/bar` et `/orders` : transition « Prête » fonctionnelle et aucune erreur console. `owner@resto.test` voit les bons après bascule vers Plateau ; `cashier@resto.test` reçoit 403 sur `/kitchen` et `/bar`.
- Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 8 est close ; la Phase 9 (caisse, paiements et tickets) est ouverte.

## Phase 9 — caisse, paiements et tickets ✅ implémentée

- Migration `2026_11_27_130000_add_phase_nine_checkout_rules.php` : 18 `CHECK`, 6 index et colonne générée `cash_sessions.open_establishment_id` garantissant une seule session ouverte par établissement. Aucune table ajoutée : **78 tables métier**, **31 migrations**. Aucun nouveau slug : **46 permissions / 9 rôles** inchangés.
- Services `CashSessionService`, `SaleCheckoutService`, `RefundService`, `DocumentService` et `PrintingService` : ouverture/clôture de caisse avec écart calculé, validation de vente en transaction, paiements mixtes, remises autorisées, remboursements compensatoires, séquences `RCP-`/`RMB-`/`CS-` et file d’impression.
- Statuts figés : ventes `draft`, `validated`, `refunded`, `cancelled` ; paiements `cash` → `confirmed`, `card`/`mobile_money` → `pending`. Seuls les espèces confirmés alimentent la caisse : aucun paiement non confirmé n’est compté comme encaissé.
- Somme des paiements strictement égale au total de la vente ; remise limitée à 10 % de `subtotal + tax`, motif d’au moins 5 caractères et autorisation par `sales.refund`. La vente validée n’est jamais supprimée ni réécrite ; un remboursement partiel la laisse `validated`, un remboursement total la passe `refunded`.
- Consommation du stock à la validation depuis `orders.stock_reservation_details` : la réservation est libérée puis un mouvement `out` est écrit avec la clé idempotente `sale-validation:{saleItemId}:{detailIndex}`. Un rejeu de validation ne crée ni paiement ni mouvement supplémentaire.
- Contrôleurs `CashController`, `SaleController` et `DocumentController` ; routes `/cash`, `/sales` et `/documents` protégées par les permissions déjà figées. Écrans Inertia correspondants avec `usePoll(5000, () => ({ only: [...] }), { mode: 'rest', background: 'pause' })` : aucun WebSocket.
- `print_jobs` reste `queued` tant qu’aucun pilote réel n’a confirmé l’impression. Le PDF 1.4 minimal généré sans dépendance tierce reste disponible en secours permanent.
- Jeu démo local idempotent ciblant `Le Baobab — Plateau` : session `CS-2026-00001`, vente validée `VTE-DEMO-0001` (500 espèces confirmés + 300 Mobile Money `pending`), vente brouillon `VTE-DEMO-0002`, reçu `RCP-2026-00001`, imprimante `Caisse 80mm` et job `queued`. Deux rejeux vérifiés : `sales=2 payments=2 movements=1 docs=1 jobs=1 sessions=1`. Aucune donnée fictive en production.
- Gate : suite dédiée **15 tests / 174 assertions** ; suite complète **162 tests / 1611 assertions** sur MySQL 8.4.9. `migrate:fresh --seed`, rollback puis `migrate`, deux rejeux du seeder, `pint`, `typecheck` et `build` verts.
- Démonstration navigateur sur `http://127.0.0.1:8000` : `cashier@resto.test` a validé `VTE-DEMO-0002` à 800 F CFA dans `CS-2026-00001` (solde théorique 11 300, dont 1 300 espèces confirmés ; les 300 Mobile Money restent `pending` et non encaissés), puis consulté `/documents` ; le PDF `RCP-2026-00002` a répondu `200` en `application/pdf` avec `content-disposition: inline; filename="RCP-2026-00002.pdf"` et les jobs d’impression sont restés `queued` avec 0 tentative. `manager@resto.test` a refusé un remboursement de 300 sur le paiement Mobile Money `pending` (« Un paiement non confirmé ne peut pas être remboursé. »), puis remboursé 200 sur des espèces confirmées : vente restée `Validée`, document `RMB-2026-00002`, sortie de caisse visible et solde théorique 11 100. `owner@resto.test` a basculé vers Plateau, clôturé `CS-2026-00001` avec un écart de 0 puis ouvert `CS-2026-00002` avec un fond de 10 000. Aucune erreur console. Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 9 est close ; la Phase 10 (Employés et rapports) s’ouvre.

## Phase 10 — Employés et rapports ✅ validée

- Migration `2026_11_27_140000_add_phase_ten_people_rules.php` : 8 `CHECK`, index de contexte sur `employees`, `attendances` et `documents`, unicité `(id, tenant_id)` sur `attendances`, table `attendance_corrections` avec FK composites `(id, tenant_id)`, clé `(tenant_id, idempotency_key)`, motif d’au moins 5 caractères et `delta_minutes = new_worked_minutes - previous_worked_minutes`. Le type `documents` accepte désormais `report`. Total : **79 tables métier**, **32 migrations**. Aucun nouveau slug : **46 permissions / 9 rôles** inchangés.
- Services `EmployeeService`, `AttendanceService` et `ReportService` : matricule unique par tenant, utilisateur rattaché obligatoirement au même tenant, une seule présence par employé et par jour, pointage/sortie verrouillés, absence motivée, corrections immuables idempotentes et audit `employee.*` / `attendance.*` / `report.generated`.
- `ReportService` reconstruit cinq rapports (`sales`, `margins`, `stocks`, `cash`, `purchases`) depuis des pièces horodatées : ventes validées/remboursées, paiements et remboursements traités, `stock_movements` signés, mouvements et sessions de caisse clôturées, réceptions fournisseur. Les lignes sont matérialisées dans un document `report` numéroté `RPT-` avec sources horodatées, puis auditées. Aucun chiffre n’est lu depuis `stock_levels`, `stock_lots`, `cash_sessions.theoretical_balance_minor`, `treasury_accounts.current_balance_minor`, `recipe_versions.cost_minor` ni `product_prices.cost_minor`. Les ventes sans `recipe_snapshot_id` affichent « Marge non calculable / pièce manquante » sans repli sur un coût mutable.
- `DocumentService` étend le rendu PDF aux rapports ; `DocumentController` conserve `/documents/{document}/pdf`. Contrôleurs `EmployeeController`, `AttendanceController` et `ReportController` ; routes `/employees` (3), `/attendance` (5) et `/reports` (2) protégées uniquement par `employees.view/manage`, `attendance.manage` et `reports.view`. Navigation mise à jour dans `AppLayout.vue`.
- Écrans Inertia `Employees/Index.vue`, `Attendance/Index.vue` et `Reports/Index.vue`. Le filtre de pointage et la génération de rapport sont réels ; l’affichage des montants mineurs a été corrigé après la démonstration : `formatCurrency()` reçoit la valeur `*_minor` telle quelle et `total_minor` est libellé « Total ».
- Jeu démo local idempotent ciblant `Le Baobab — Plateau` : employés `EMP-DEMO-01` (Yao Kouassi) et `EMP-DEMO-02` (Fatou Diallo), deux présences au `2026-01-07`, correction `480 → 495` (+15), clé `demo:attendance:0001` et rapport `sales` matérialisé. Deux rejeux vérifiés : `employees=2`, `attendances=2`, `corrections=1`, `reports=1`, `cash_sessions=1`, sans réouverture de session caisse. Aucune donnée fictive en production.
- Gate : suite dédiée **16 tests / 191 assertions** (`PhaseTenSchemaTest`, `PhaseTenHttpTest`, `EmployeeServiceTest`, `AttendanceServiceTest`, `ReportServiceTest`) ; suite complète **178 tests / 1802 assertions** sur MySQL 8.4.9. Chaque chiffre est traçable à une pièce immuable ; aucun chiffre n’est recalculé depuis un état mutable. `migrate:fresh --seed`, `migrate:rollback --step=1`, `migrate`, `pint`, `typecheck` et `build` verts.
- Démonstration navigateur sur `http://127.0.0.1:8000` avec `manager@resto.test` après bascule vers `Le Baobab — Plateau` : `/employees` affiche 2 dossiers et 2 actifs ; `/attendance?date=2026-01-07` affiche 1 présent (495 min), 1 absent et la correction `480 → 495` (+15, clé `demo:attendance:0001`) ; `/reports` génère `RPT-2026-00002` (document `3`) pour `sales` sur `2026-01-07` avec brut/déclaré/total `800 F CFA`, confirmé `500 F CFA`, pending `300 F CFA`, remboursé `0 F CFA`, sources `sale:VTE-DEMO-0001`, `payment:1`, `payment:2`. Le PDF `/documents/3/pdf` répond `200` en `application/pdf` avec `content-disposition: inline; filename="RPT-2026-00002.pdf"`. Aucun message console warning/error. Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 10 est close ; la Phase 11 (notifications, PWA et synchronisation hors connexion) s’ouvre.

## Phase 11 — Notifications, PWA et synchronisation hors connexion ✅ validée

- 33e migration `2026_11_27_150000_add_phase_eleven_notification_sync_rules.php` : `notifications.dedupe_key` unique par tenant, index de contexte sur `notifications`, `notification_preferences`, `sync_events` et `sales`, colonnes `sales.source` (`pos`/`offline`) et `client_created_at`, et 5 `CHECK` réversibles. Le total reste **79 tables métier** et passe à **33 migrations** ; le catalogue reste figé à **46 permissions / 9 rôles** (`sales.create` suffit à la synchronisation, `sync.manage` n’est pas dupliqué).
- `NotificationService` émet `order_ready`, `order_late`, `stock_low`, `stock_out`, `cash_close` et `sync_error`, dédupliqués par utilisateur via `dedupe_key` suffixée `:{userId}` ; une préférence absente vaut activée, aucun canal externe n’est simulé. `AlertService::scan()` lit `config('resto.alerts')` (20 min de retard, 5 unités de seuil bas, 12 h de session ouverte) et est appelé depuis le tableau de bord.
- Routes `/notifications`, `/notifications/preferences`, `/notifications/{notification}/read` et `/offline` : liste, préférences `in_app`, `markRead` et file locale avec polling Inertia v3 à 5 s (`mode: 'rest'`, `background: 'pause'`). Aucun WebSocket.
- API `POST /api/v1/sync/sales` sous Sanctum et middleware `api.tenant` : `X-Tenant-Id` et `X-Establishment-Id` revalidés côté serveur, permission `sales.create`. Première synchronisation `201`, rejeu idempotent `200` avec `replayed: true`, conflit `409` avec la liste des champs en désaccord. La vente synchronisée reste `draft`, `source = 'offline'`, avec `idempotency_key = UUID client` ; aucun stock n’est consommé ni réservé avant validation en caisse.
- `SyncService` recalcule tous les prix via `PriceService` : le prix client ne sert qu’à détecter un conflit. Les conflits sont tracés dans `sync_events` (`synced`/`conflict`) et notifiés une seule fois par `sync_error`. Un rejeu après conflit avec la même clé peut corriger le prix ; un UUID déjà utilisé pour une autre clé reste rejeté.
- PWA sans dépendance : `public/manifest.webmanifest`, icônes 192/512, `public/sw.js`, `public/offline.html`. La navigation est `network-first` avec repli hors ligne ; seuls les assets `/build/`, `/icons/`, le manifeste et le favicon sont mis en cache, jamais une page HTML authentifiée. `resources/js/offline/` fournit UUID natif, IndexedDB et file d’attente ; les produits sont copiés en objets plats avant `put()` car les proxies Vue ne sont pas clonables.
- Gate rejoué : la même vente hors ligne envoyée deux fois ne crée qu’une seule vente ; le stock reste à `qty = 17.000`, `reserved = 0.000`, et le conflit de prix est affiché avec les valeurs client/serveur.
- Suite dédiée **15 tests / 139 assertions** (`PhaseElevenSchemaTest`, `PhaseElevenNotificationTest`, `PhaseElevenSyncTest`) ; suite complète **193 tests / 1941 assertions** sur MySQL 8.4.9. `migrate:fresh --seed`, rollback puis `migrate`, `pint`, `typecheck` et `build` verts.
- Démonstration navigateur sur `http://127.0.0.1:8000` avec `cashier@resto.test` : `/notifications` affiche 3 notifications et 2 non lues ; `markRead` passe à 1 non lue, la préférence `order_late` est désactivée puis restaurée. Sur `/offline`, le brouillon `8b93af96-…` est synchronisé (`201`) puis rejoué (`200`, `replayed: true`) sans doublon ; le brouillon corrompu `dd652696-…` renvoie `409` et l’écran affiche « Conflit détecté — client : 1 / serveur : 800 ». Aucune erreur applicative en console ; seul le `409` attendu est journalisé par le navigateur. Validation utilisateur reçue le 27 novembre 2026 : « Oui, ouvrir Phase 12 ». La Phase 11 est close ; la Phase 12 est ouverte.

## Phase 12 — Tests complets, sécurité et déploiement ✅ validée le 27 novembre 2026

- 34e migration `2026_11_27_160000_add_phase_twelve_security_rules.php` : secret TOTP chiffré, horodatages MFA et table `mfa_recovery_codes` (hash unique par utilisateur). Total **80 tables métier / 34 migrations** ; catalogue figé à **46 permissions / 9 rôles**.
- MFA TOTP native sans dépendance : inscription `/mfa/setup` (mot de passe + TOTP), challenge `/mfa/challenge`, codes de récupération à usage unique, secret masqué dans `User`, middleware `mfa` appliqué aux pages et aux routes API avec réponse JSON `403 { mfa_required: true }`. `RESTO_ENFORCE_MFA` est évalué dans **tous** les environnements (défaut `false`) ; une fois à `true`, il impose la MFA à `owner` / `is_platform_admin`. Les comptes déjà inscrits restent challengés.
- Gestion des jetons Sanctum : `GET/POST/DELETE /api/v1/tokens` réservé à une session web de première partie et MFA-vérifiée. Un bearer token ne peut ni créer ni révoquer de jeton ; la synchronisation exige la portée `sales.create` et le marqueur interne `mfa-verified`. Expiration 30 jours, portances limitées aux permissions du titulaire, révocation immédiate auditée. Limiteurs `api` (120/min), `sync` (30/min) et `mfa` (5/min) enregistrés dans `AppServiceProvider::boot()` ; `login` (5/min) appliqué dans `LoginRequest`.
- En-têtes de sécurité globaux (`SecurityHeaders`, `X-Powered-By` retiré), HSTS en HTTPS + production seulement, `TRUSTED_PROXIES` explicite sans repli `*` appliqué via `TrustConfiguredProxies`, hôtes non autorisés rejetés en `400`, CORS configuré par origines.
- Concurrence MySQL durcie : `DocumentService::nextNumber()` (`insertOrIgnore()` + `lockForUpdate()`) et délégation depuis `StationTicketService` ; une seule clôture caisse concurrente et un seul rejeu hors ligne concurrent aboutissent.
- Sauvegardes chiffrées sans binaire `openssl` externe : `BackupCrypto` (AES-256-CBC, PBKDF2-SHA256 100 000 itérations, HMAC-SHA256, SHA-256) et commandes `resto:backup` / `resto:restore`. Restauration réelle vérifiée : sonde supprimée, `88 tables, 34 migrations, 3 utilisateurs` conservés ; phrase erronée refusée sans écriture. Les binaires MySQL sont fournis par `BACKUP_MYSQLDUMP` et `BACKUP_MYSQL` si absents du PATH.
- Suite dédiée **41 tests / 270 assertions** (`BackupCryptoTest`, `PhaseTwelveSchemaTest`, `MfaTest`, `TokenApiTest`, `SecurityTest`, `PhaseTwelveConcurrencyTest`) ; suite complète **234 tests / 2211 assertions** sur MySQL 8.4.9 avec le binaire PHP **8.4.28** local. `pint`, `typecheck` et `build` verts.
- Démonstration navigateur sur `http://127.0.0.1:8000` avec `owner@resto.test` : inscription MFA (`/mfa/setup`), 8 codes de récupération affichés sur `/mfa/challenge`, validation TOTP puis `/dashboard` (audit `auth.mfa_enabled`/`auth.mfa_verified`). Les jetons Sanctum ont été créés (`201`, portée `sales.create` plus marqueur interne `mfa-verified`), listés sans secret, utilisés en Bearer sur `/api/v1/me` (`200`), révoqués (`200`) ; aucune erreur console. La MFA a été désactivée ensuite pour restaurer l’état démo (`0` jeton, `0` code de récupération).
- Exploitation : [runbook](docs/08-runbook.md) et [guide utilisateur](docs/09-guide-utilisateur.md). Checklist sécurité validée, documentation complète, démonstration jouée. Validation utilisateur reçue le 27 novembre 2026 : « Valider et clore ». La Phase 12 est close.
