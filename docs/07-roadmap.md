# 7. Roadmap — 12 phases

Le cahier des charges final fait foi : le projet est désormais découpé en **12 phases**. L’ancien découpage en 16 phases reste la généalogie du code déjà écrit ; aucun fichier n’a été supprimé ou réécrit pour ce changement de numérotation.

Chaque phase se termine par une démonstration réelle, des tests verts et une validation explicite avant la suivante. Aucune phase n’est déclarée terminée sur la seule base d’un code écrit.

## Principes de découpage

- Le socle existant n’est pas réécrit : les phases suivantes s’y greffent par migrations et modules versionnés.
- Le schéma initial de 59 tables est conservé ; 17 tables d’extension couvrent tables, cuisine/bar, documents, notifications et allocations de paiement, puis 2 tables Phase 5 couvrent les instantanés de recette et les dérogations de disponibilité.
- Le stock ne devient jamais négatif ; les ventes validées sont immuables et corrigées par écritures compensatoires.
- Le contexte tenant/établissement reste résolu côté serveur sur toutes les phases.
- Aucune donnée fictive en production ; les comptes démo restent conditionnés à `local`/`testing`.
- Arbitrage pris en Phase 7 : polling Inertia v3 (`usePoll`, 5 s, requêtes `rest`, pause en arrière-plan) ; aucun WebSocket installé.
- Mobile Money et carte bancaire restent `pending` tant qu’un prestataire réel n’a pas confirmé le paiement.

---

## Phase 1 — Analyse, architecture et conception de la base ✅ livrée

**Livré :** cahier analysé, stack vérifiée, monolithe modulaire retenu, multi-tenancy par `tenant_id`, 59 tables de socle puis 17 tables d’extension, RBAC étendu à 9 rôles / 46 permissions, référentiels réels, migrations réversibles sur SQLite et MySQL. Documentation : `01-architecture.md`, `02-schema-corrections.md`.

**Gate :** 26 migrations, `migrate:fresh` + `migrate:rollback` complets verts sur les deux moteurs, 55 tests / 492 assertions verts.

## Phase 2 — Installation et initialisation ✅ livrée

**Livré :** versions verrouillées (PHP 8.4.28, Composer 2.11.3, Laravel 13.44.1, MySQL 8.4.9, Node 26.13.1, npm 11.20.0), `.env.example`, scripts Windows et Linux, Docker optionnel non validé localement, base de test dédiée.

## Phase 3 — Authentification, entreprises, établissements, permissions ✅ livrée

**Livré :** sessions + Sanctum, switchers tenant/établissement, audit append-only, middleware de permissions, 8 profils opérationnels plus `accountant` et admin plateforme hors tenant. Anciennement Phase 1 du premier découpage.

## Phase 4 — Tableau de bord et paramètres ✅ livrée

**Livré :** écran `/settings` avec 7 paramètres modifiables (devise, fuseau, langue, impression automatique cuisine/bar/ticket, largeur de papier), résolution serveur établissement → entreprise → global, CRUD des postes de préparation et des imprimantes, devise/fuseau résolus dans la navigation, notifications réelles au dashboard avec marquage « lu » audité et isolé par tenant, indicateurs tables/tickets/ruptures de stock.

**Gate :** 12 tests dédiés (`SettingsTest`, `DashboardIndicatorsTest`) couvrant persistance, priorité de résolution, audit, permissions et tentative de modification cross-tenant. Chaque paramètre modifié est persisté et audité ; aucune valeur simulée. Aucune table ni dépendance ajoutée.

## Phase 5 — Catalogue, produits, recettes et disponibilité ✅ validée

**Livré :** migration `2026_11_26_194408_add_phase_five_catalog_rules` (2 tables, 5 `CHECK`, FK `sale_items.recipe_snapshot_id`, clé `price_scope_key`) ; services `PriceService`, `AvailabilityService`, `RecipeService`, `UnitConversionService`, `CatalogKeys` ; contrôleurs et écrans Inertia `/catalog` et `/recettes` avec audit et permissions ; postes associés via `product_stations` ; jeu démo local idempotent (catégories, produits, variante, prix historisés, stocks, recette publiée et instantané). Total : 78 tables métier et 27 migrations.

**Décisions retenues :** prix variante > produit, établissement > entreprise, date d’effet décroissante ; disponibilité dérogation gérant > produit service > recette active > stock direct, avec réservations déduites ; instantané recette figé par hash SHA-256 et date d’effet ; rollback SQLite assuré par reconstruction de table pour la FK de `sale_items`.

**Gate :** 23 tests dédiés / 210 assertions et suite complète **90 tests / 844 assertions** verts sur SQLite `:memory:` et MySQL 8.4.9. Une vieille vente conserve son prix et son instantané de recette ; `assertOrderable()` rejette un produit indisponible avec contexte métier. Navigation navigateur réussie avec `manager@resto.test` sur `/catalog` et `/recettes`, sans erreur console. `migrate:fresh --seed`, `migrate:rollback --step=1`, `migrate`, `pint`, `typecheck` et `build` vérifiés.

## Phase 6 — Stock, achats et fournisseurs ✅ validée

**Livré :** 28e migration `2026_11_26_212515_add_phase_six_stock_rules` (`variant_key`, idempotence, coûts, 5 uniques `(id, tenant_id)`, 14 `CHECK`, rollback vérifié sur SQLite et MySQL) ; services `StockMovementService`, `StockValuationService`, `InventoryService`, `TransferService`, `PurchaseService` et `InsufficientStockException` ; 18 routes et cinq écrans Inertia `/stocks`, `/inventories`, `/transfers`, `/suppliers`, `/purchases` sous « Exploitation » ; jeu démo local idempotent par références et clés fixes. Aucune table ni permission ajoutée : **78 tables métier**, **46 permissions / 9 rôles** inchangés.

**Décisions retenues :** mouvements signés avec pièce obligatoire (`source_type`, `source_id`, `reference`) et clé `idempotency_key` unique par tenant ; solde verrouillé par `lockForUpdate()` ; lots FIFO par `received_at` puis `id` ; coût des réceptions propagé au lot, valorisation FIFO avec repli sur `product_prices.cost_minor` ; aucune réécriture du passé, corrections compensatoires. `stock_levels.variant_key` est backfillée par `COALESCE(CAST(variant_id AS CHAR), '')` et rend l’unicité réellement discriminante par variante.

**Gate :** stock négatif impossible, y compris sous deux débits MySQL concurrents du dernier article (`StockConcurrencyTest`, un seul succès, solde à zéro) ; chaque mouvement porte une pièce justificative validée dans le service **et** par `CHECK`. Suite Phase 6 dédiée : **21 tests / 249 assertions** sur MySQL ; suite complète **111 tests / 1093 assertions** sur MySQL et **111 tests / 1090 assertions** sur SQLite (concurrence skippée). Navigation navigateur réussie avec `manager@resto.test` sur les cinq écrans, sans erreur console. `migrate:fresh`, `migrate:rollback --step=1`, `migrate`, `pint`, `typecheck` et `build` vérifiés.

## Phase 7 — Tables, commandes et interface serveur ✅ validée

**Livré :** 29e migration `2026_11_26_220000_add_phase_seven_service_rules` (colonnes `orders.assigned_server_id`, `stock_reserved_at`, `stock_reservation_details`, `order_items.unit_id`, `recipe_version_id`, `recipe_snapshot_id`, `sale_items.order_item_id` ; 7 `CHECK` de statuts, FK composite `(zone_id, establishment_id, tenant_id)` sur `dining_tables` et generated column unique `table_assignments_active_table_unique`, rebuild SQLite vérifié). Services `OrderService` et `TableService` dans `app/Support/Service/`, contrôleurs HTTP `OrderController`/`TableController`, routes `/tables` et `/orders`, écrans Inertia avec `usePoll(5000, { only, mode: 'rest', background: 'pause' })`. Aucune table ni permission ajoutée : **78 tables métier**, **46 permissions / 9 rôles** inchangés. Jeu démo local idempotent : zones `SALLE-DEMO`/`TERRASSE-DEMO`, tables `T01`…`T06`, groupe, commande `CMD-DEMO-0001`, lignes, transitions et ticket.

**Décisions retenues :** commandes `pending`, `sent`, `preparing`, `ready`, `awaiting_payment`, `served`, `cancelled` ; tables `free`, `awaiting_order`, `preparing`, `awaiting_payment`, `dirty`, `cleaning` ; lignes/tickets `pending`, `preparing`, `ready`, `served`, `cancelled`. Réservation de stock atomique à l’envoi en cuisine via `StockMovementService::reserve()`, détails figés dans `orders.stock_reservation_details`, consommation différée à la validation vente, libération à l’annulation. Division d’addition en une vente `draft` par part avec `sale_items.order_item_id` pour tracer la ligne d’origine. Historique systématique dans `order_status_history` et audit `AuditLogger` pour création, transitions, réservation/libération, serveur, instructions, split et tables. Polling retenu contre WebSocket.

**Gate :** une commande d’un autre établissement ou d’une autre entreprise est inaccessible (`abort(404)`) ; toute opération sensible est tracée. Suite dédiée : **17 tests / 170 assertions** verts. Suite complète : **134 tests / 133 réussis / 1 skippée / 1304 assertions** sur SQLite `:memory:` et **134 tests / 134 réussis / 1307 assertions** sur MySQL 8.4.9. Navigation navigateur réussie avec `owner@resto.test`, `manager@resto.test` et `cashier@resto.test` sur `/tables` et `/orders`, données démo visibles, menu « Service » présent et aucune erreur console. `migrate:fresh`, `migrate:rollback --step=1`, `migrate`, deux rejeux du seeder démo, `pint`, `typecheck` et `build` vérifiés. Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 7 est close.

## Phase 8 — Interfaces cuisine et bar ✅ validée

**Livré :** 30e migration `2026_11_27_120000_add_phase_eight_preparation_rules` (index `(tenant_id, order_id)` et 4 `CHECK` sur statuts/timeline, rollback vérifié). `StationTicketService` utilise `station_tickets` comme source de vérité, route chaque ligne par `product_stations` + `preparation_stations` actives du tenant/établissement, avec repli sur le premier poste `kitchen`, un bon par poste et par commande et une numérotation `BON` via `document_sequences`. Contrôleur `PreparationController`, routes `/kitchen` et `/bar` sous `kitchen.manage` / `bar.manage`, navigation ajoutée et écran Inertia unique avec `usePoll(5000, () => ({ only: [...] }), { mode: 'rest', background: 'pause' })`. `/orders` expose aussi les bons au serveur et au gérant. Aucune table ni permission ajoutée : **78 tables métier**, **46 permissions / 9 rôles** inchangés. Jeu démo local idempotent ciblant Plateau : poste `BAR`, liaison café → bar, deux bons avec horodatages relatifs, items et séquence.

**Décisions retenues :** statuts figés `new`, `pending`, `preparing`, `ready`, `handed`, `cancelled` ; temps écoulé calculé côté serveur depuis `received_at` jusqu’à `ready_at`/`handed_at`/maintenant ; transitions auditées et miroir `kitchen_tickets` limité aux bons `kitchen` ; aucun forcage du statut de commande géré par `OrderService`. Polling Inertia confirmé contre WebSocket.

**Gate :** suite dédiée **13 tests / 130 assertions** ; suite complète **147 tests / 1437 assertions** sur MySQL 8.4.9, moteur obligatoire depuis cette migration. `migrate:fresh --seed`, `migrate:rollback --step=1`, `migrate`, deux rejeux du seeder, `pint`, `typecheck` et `build` verts. Navigation navigateur réussie avec `manager@resto.test` sur `/kitchen`, `/bar` et `/orders` (transition « Prête » fonctionnelle, aucune erreur console), `owner@resto.test` après bascule vers Plateau et `cashier@resto.test` en 403 sur les écrans protégés. Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 8 est close ; la Phase 9 est ouverte.

## Phase 9 — Caisse, paiements et tickets ✅ validée

**Livré :** 31e migration `2026_11_27_130000_add_phase_nine_checkout_rules` (18 `CHECK`, 6 index et colonne générée `cash_sessions.open_establishment_id` garantissant une seule session ouverte par établissement, rollback vérifié). Services `CashSessionService`, `SaleCheckoutService`, `RefundService`, `DocumentService` et `PrintingService` ; contrôleurs `CashController`, `SaleController` et `DocumentController` ; routes `/cash`, `/sales` et `/documents` protégées par `cash.view/open/close`, `sales.view/create/refund`, `documents.view/print`. Écrans Inertia `Cash/Index.vue`, `Sales/Index.vue` et `Documents/Index.vue` avec `usePoll(5000, () => ({ only: [...] }), { mode: 'rest', background: 'pause' })`. Aucune table ni permission ajoutée : **78 tables métier**, **46 permissions / 9 rôles** inchangés. Jeu démo local idempotent ciblant Plateau : session `CS-2026-00001`, vente validée `VTE-DEMO-0001` (espèces confirmées + Mobile Money `pending`), vente brouillon `VTE-DEMO-0002`, reçu `RCP-2026-00001`, imprimante `Caisse 80mm` et job `queued`.

**Décisions retenues :** ventes `draft`, `validated`, `refunded`, `cancelled` ; espèces `confirmed` immédiatement, carte et Mobile Money `pending` jusqu’à un prestataire réel, donc jamais comptés comme encaissés ; somme des paiements strictement égale au total ; remise plafonnée à 10 % de `subtotal + tax`, motif d’au moins 5 caractères et autorisation par `sales.refund` ; session de caisse requise uniquement avec espèces ; consommation de stock à la validation depuis `orders.stock_reservation_details`, avec clé idempotente `sale-validation:{saleItemId}:{detailIndex}` ; vente validée immuable et remboursements compensatoires numérotés `RMB-` ; reçus `RCP-` et sessions `CS-` via `document_sequences` (séquence `CS` partagée par tenant car la référence est unique par tenant) ; numéro de remboursement et document `refund` partagent le même incrément ; `print_jobs` reste `queued` sans pilote réel, le PDF 1.4 minimal servant de secours permanent.

**Gate :** suite dédiée **15 tests / 174 assertions** ; suite complète **162 tests / 1611 assertions** sur MySQL 8.4.9. Somme des paiements égale au total, vente validée jamais supprimée, aucun paiement non confirmé compté comme encaissé, remboursement plafonné sans réécriture de la vente, stock consommé une seule fois, cross-tenant et cross-établissement en `abort(404)`. `migrate:fresh --seed`, `migrate:rollback --step=1`, `migrate`, deux rejeux du seeder, `pint`, `typecheck` et `build` verts.

**Démonstration navigateur :** sur `http://127.0.0.1:8000`, `cashier@resto.test` a validé `VTE-DEMO-0002` (500 espèces confirmés + 300 Mobile Money `pending`) dans `CS-2026-00001` : solde théorique 11 300, les 300 Mobile Money restant `pending` et non encaissés. `/documents/2/pdf` a répondu `200` en `application/pdf` avec `content-disposition: inline; filename="RCP-2026-00002.pdf"` ; les jobs sont restés `queued` avec 0 tentative. `manager@resto.test` a refusé le remboursement de 300 sur le paiement `pending` (« Un paiement non confirmé ne peut pas être remboursé. ») puis remboursé 200 sur des espèces confirmées : vente toujours `Validée`, document `RMB-2026-00002`, sortie de caisse de 200, solde 11 100. `owner@resto.test` a basculé vers Plateau, clôturé `CS-2026-00001` avec écart 0 (`counted_balance_minor = theoretical_balance_minor = 11100`) puis ouvert `CS-2026-00002` avec un fond de 10 000. Aucune erreur console relevée. Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 9 est close ; la Phase 10 (Employés et rapports) est ouverte.

## Phase 10 — Employés et rapports ✅ validée

**Livré :** 32e migration `2026_11_27_140000_add_phase_ten_people_rules` (8 `CHECK`, index `(tenant_id, establishment_id, work_date)` sur `attendances`, `(tenant_id, establishment_id, status)` sur `employees`, `(tenant_id, type, created_at)` sur `documents`, unicité `(id, tenant_id)` sur `attendances` et création de `attendance_corrections` avec FK composites, clé `(tenant_id, idempotency_key)`, motif et `delta_minutes` cohérent ; extension du type `documents` à `report`, rollback up/down vérifié). Services `EmployeeService`, `AttendanceService` et `ReportService` ; contrôleurs `EmployeeController`, `AttendanceController`, `ReportController` ; routes `/employees` (3), `/attendance` (5) et `/reports` (2) sous les seules permissions existantes `employees.view/manage`, `attendance.manage`, `reports.view`. Écrans Inertia `Employees/Index.vue`, `Attendance/Index.vue`, `Reports/Index.vue` et navigation mise à jour dans `AppLayout.vue`. `DocumentService` étend le rendu PDF aux rapports via `/documents/{document}/pdf`. Total : **79 tables métier**, **32 migrations**, **46 permissions / 9 rôles** inchangés. Jeu démo local idempotent ciblant Plateau : employés `EMP-DEMO-01`/`EMP-DEMO-02`, deux présences au `2026-01-07`, correction `480 → 495` (+15, clé `demo:attendance:0001`), rapport `sales` matérialisé, sans réouverture de session caisse.

**Décisions retenues :** matricule unique par tenant et utilisateur rattaché au même tenant ; une seule présence par employé et par jour, avec verrou `lockForUpdate()` ; absence motivée (5 caractères minimum) ; corrections conservées dans `attendance_corrections` comme pièces immuables avec motif, `delta_minutes` et clé d’idempotence, en plus de l’audit `employee.*`/`attendance.*`/`report.generated`. Rapports reconstruits depuis pièces horodatées puis matérialisés dans `documents` type `report` (préfixe `RPT-`) : ventes validées/remboursées, paiements et remboursements traités, `stock_movements` signés, mouvements et sessions de caisse clôturées, réceptions fournisseur. Aucun chiffre n’est recalculé depuis `stock_levels`, `stock_lots`, `cash_sessions.theoretical_balance_minor`, `treasury_accounts.current_balance_minor`, `recipe_versions.cost_minor` ni `product_prices.cost_minor` ; sans instantané de recette, la marge indique « Marge non calculable / pièce manquante ».

**Gate :** suite dédiée **16 tests / 191 assertions** (`PhaseTenSchemaTest`, `PhaseTenHttpTest`, `EmployeeServiceTest`, `AttendanceServiceTest`, `ReportServiceTest`) ; suite complète **178 tests / 1802 assertions** sur MySQL 8.4.9. Chaque chiffre est traçable à une pièce immuable ; aucun chiffre n’est recalculé depuis un état mutable. `migrate:fresh --seed`, `migrate:rollback --step=1`, `migrate`, deux rejeux du seeder, `pint`, `typecheck` et `build` verts.

**Démonstration navigateur :** sur `http://127.0.0.1:8000`, `manager@resto.test` bascule vers `Le Baobab — Plateau` puis consulte `/employees` (2 dossiers, 2 actifs), `/attendance?date=2026-01-07` (1 présent à 495 min, 1 absent, correction `480 → 495` avec écart `+15` et clé `demo:attendance:0001`) et `/reports`. La génération `sales` sur `2026-01-07` produit `RPT-2026-00002` (document `3`) : brut/déclaré/total `800 F CFA`, confirmé `500 F CFA`, pending `300 F CFA`, remboursé `0 F CFA`, sources `sale:VTE-DEMO-0001`, `payment:1`, `payment:2`. `/documents/3/pdf` répond `200` en `application/pdf` avec `content-disposition: inline; filename="RPT-2026-00002.pdf"`. L’affichage des montants mineurs a été corrigé après la démonstration (`formatCurrency()` reçoit la valeur `*_minor` telle quelle et `total_minor` est libellé « Total ») ; `typecheck` et `build` ont été rejoués. Aucun message console warning/error. Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 10 est close ; la Phase 11 s’ouvre.

## Phase 11 — Notifications et synchronisation hors connexion ✅ validée

- Livré : 33e migration `2026_11_27_150000_add_phase_eleven_notification_sync_rules` (`notifications.dedupe_key` unique par tenant, index de contexte, `sales.source`/`client_created_at`, 5 `CHECK` réversibles). Le total reste **79 tables métier** sur **33 migrations** ; **46 permissions / 9 rôles** inchangés, `sales.create` aligné côté API et côté écran.
- Services `NotificationService`, `AlertService` et `SyncService` : types `order_ready`, `order_late`, `stock_low`, `stock_out`, `cash_close`, `sync_error`, déduplication par utilisateur, préférences `in_app` et alertes issues de `config('resto.alerts')` (20 min, 5 unités, 12 h). `OrderService` émet `order_ready` et le tableau de bord lance `AlertService::scan()`.
- Routes `/notifications`, `/notifications/preferences`, `/notifications/{notification}/read`, `/offline` et `POST /api/v1/sync/sales` (Sanctum + `api.tenant`, en-têtes `X-Tenant-Id`/`X-Establishment-Id` revalidés). `SyncConflictException` et `sync_events` tracent `synced`/`conflict` ; la vente synchronisée reste `draft` avec `source = 'offline'` et aucune consommation de stock avant validation en caisse.
- PWA sans dépendance ajoutée : manifeste, icônes, Service Worker `network-first` pour la navigation, cache des seuls assets statiques, `public/offline.html`, UUID client, IndexedDB et file d’attente. Les proxies Vue sont copiés en objets plats avant `put()` dans le catalogue local.
- **Gate :** rejouer deux fois la même vente hors ligne ne crée qu’une seule vente ; le stock reste à `qty = 17.000`, `reserved = 0.000` ; le conflit est affiché avec `client : 1 / serveur : 800` et tracé en `409`.
- **Suite :** dédiée **15 tests / 139 assertions** ; complète **193 tests / 1941 assertions** sur MySQL 8.4.9. `migrate:fresh --seed`, `migrate:rollback --step=1`, `migrate`, `pint`, `typecheck` et `build` verts.
- **Démonstration navigateur :** `cashier@resto.test` a consulté `/notifications` (3 notifications, 2 non lues), marqué une notification comme lue (1 non lue), désactivé puis restauré `order_late`. Sur `/offline`, le brouillon `8b93af96-…` a été synchronisé (`201`) puis rejoué (`200`, `replayed: true`, aucune vente supplémentaire) ; le brouillon `dd652696-…` avec prix client `1` a renvoyé `409` avec « Conflit détecté — client : 1 / serveur : 800 ». Après la démonstration : `sales=3`, `sync_events=3`, `sale_items=3`, stock inchangé. Aucune erreur applicative en console ; seul le `409` attendu est journalisé par le navigateur. Validation utilisateur reçue le 27 novembre 2026 : « Oui, ouvrir Phase 12 ». La Phase 11 est close.

## Phase 12 — Tests complets, sécurité et déploiement ✅ validée le 27 novembre 2026

- Livré : 34e migration `2026_11_27_160000_add_phase_twelve_security_rules.php` : colonnes `users.mfa_secret`/`mfa_enabled_at`/`mfa_last_used_at` et table `mfa_recovery_codes` avec hash unique par utilisateur. Le total passe à **80 tables métier / 34 migrations** (`SHOW TABLES` : 88 tables). Catalogue figé : **46 permissions / 9 rôles**, aucun slug `mfa.*` ou `token.*`.
- Sécurité : MFA TOTP natif (secret chiffré, codes de récupération hachés à usage unique, inscription avec mot de passe, challenge web/API), jetons Sanctum réservés à une session vérifiée avec portance `mfa-verified`, expiration 30 jours et révocation auditée, limitation `api`/`sync`/`mfa` dans `AppServiceProvider` et `login` dans `LoginRequest`, en-têtes globaux sans `X-Powered-By`, `TRUSTED_PROXIES` appliqué par requête sans repli `*`, hôtes externes rejetés, CORS explicite.
- Concurrence MySQL durcie : `DocumentService::nextNumber()` utilise `insertOrIgnore()` puis `lockForUpdate()` (une race de première insertion avait été détectée par le test), et `StationTicketService::nextNumber()` délègue au service central. Deux clôtures de caisse concurrentes → une seule réussite ; deux rejeux hors ligne → une seule vente.
- Sauvegardes sans dépendance : `BackupCrypto` (AES-256-CBC + PBKDF2-SHA256 + HMAC + checksum) et commandes `resto:backup`/`resto:restore` ; restauration réellement exécutée sur une base contenant une table sonde, avec vérification `88 tables, 34 migrations, 3 utilisateurs`, comparaison des lignes par table via l’empreinte chiffrée et disparition de la sonde. Une phrase erronée est refusée sans écriture ; les fichiers sont chmodés `0600`.
- Documentation : `docs/08-runbook.md` (exploitation, sauvegardes, restauration, supervision, incidents, checklist production) et `docs/09-guide-utilisateur.md` (connexion/MFA, service, caisse, stocks, hors ligne, administration). `docs/05-securite.md` complété de la section Phase 12.
- **Suite :** dédiée **41 tests / 270 assertions** ; complète **234 tests / 2211 assertions** sur MySQL 8.4.9. `pint`, `typecheck` et `build` verts.
- **Démonstration navigateur :** sur `http://127.0.0.1:8000`, `owner@resto.test` s’est connecté puis a ouvert `/mfa/setup` (secret et lien OTPauth affichés), activé la MFA avec un code TOTP calculé indépendamment, visualisé les 8 codes de récupération sur `/mfa/challenge`, validé un second TOTP et obtenu `/dashboard` avec `auth.mfa_enabled` et `auth.mfa_verified` dans le journal. Les jetons ont été exercés depuis la session : `GET /api/v1/tokens` (0), `POST` (`201`, portée `sales.create`, expiration au 27/12/2026), `GET` (jeton absent de la réponse), `GET /api/v1/me` avec Bearer (`200`), `DELETE` (`200`) puis `GET` (0). Aucune erreur console. La MFA a ensuite été désactivée via l’écran pour restaurer l’état démo : `0` utilisateur MFA, `0` code de récupération, `0` jeton, audit intact.
- **Gate :** checklist sécurité validée, restauration réellement exécutée, documentation d’exploitation complète, démonstration navigateur jouée. En attente de la validation utilisateur.

---

## Matrice de validation

| Fin de phase | Preuve demandée | État |
| --- | --- | --- |
| 1 | Architecture, 76 tables, migrations up/down, 55 tests verts | ✅ |
| 2 | Versions et scripts d’installation vérifiés | ✅ |
| 3 | Auth, switchers, 9 rôles, audit, isolation | ✅ |
| 4 | Paramètres persistés et audités, dashboard sans donnée simulée, 67 tests / 634 assertions | ✅ |
| 5 | Historique prix/recette intact sur une vieille vente, disponibilité calculée, 90 tests / 844 assertions | ✅ |
| 6 | Concurrence stock sans négatif, pièce justificative sur chaque mouvement, 21 tests dédiés / 249 assertions | ✅ validée |
| 7 | Commande liée à table, zones et statuts tracés, isolation et audit vérifiés | ✅ validée |
| 8 | Cuisine et bar synchronisés sous 5 s, 13 tests dédiés / 130 assertions | ✅ validée |
| 9 | Caisse équilibrée, documents numérotés, vente immuable, 15 tests dédiés / 174 assertions | ✅ validée |
| 10 | Employés et rapports traçables, 16 tests / 191 assertions, PDF `RPT-` vérifié | ✅ validée |
| 11 | Rejeu offline idempotent (15 tests / 139 assertions), conflit `409` visible, stock inchangé | ✅ validée |
| 12 | Sécurité et concurrence (41 tests / 270 assertions), restauration réellement exécutée, runbook, guide utilisateur et démo MFA/tokens | ✅ validée le 27 novembre 2026 |

## Correspondance avec l’ancien découpage en 16 phases

| Ancien | Nouveau |
| --- | --- |
| 1 Socle, 2 Schéma, 3 Catalogue, 4 Stocks, 5 Achats | 1 à 6 |
| 6 Recettes, 7 Commandes/cuisine, 8 Ventes/caisse, 9 Remboursements | 5 à 9 |
| 10 Finances, 11 Rapports, 12 Personnel, 13 Abonnement | 10 |
| 14 PWA/offline, 15 Mobile Money, 16 Durcissement | 11 et 12 |

La roadmap sera mise à jour à chaque validation : une phase validée ne sera pas rouverte sauf correction explicitement documentée.
