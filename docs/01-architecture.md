# 1. Décisions d’architecture

## 1.1 Contexte et versions verrouillées

| Composant | Version installée / retenue |
| --- | --- |
| PHP | 8.4.28 NTS |
| Composer | 2.11.3 |
| Laravel | 13.11.0 (framework 13.44.1) |
| MySQL | 8.4.9 (local sur `127.0.0.1:3307`) |
| Node | 26.13.1 |
| npm | 11.20.0 |
| Vue | 3.5.x |
| Inertia | serveur `inertiajs/inertia-laravel` v3.8.0 ; client `@inertiajs/vue3` 3.11.0 |
| Tailwind | 4.x |
| TypeScript | 6.x avec `vue-tsc` |

Aucune dépendance métier supplémentaire n’a été ajoutée sans accord : RBAC est implémenté localement, pas avec Spatie.

## 1.2 Forme applicative

**Monolithe modulaire** plutôt que microservices.

Raisons :
- cohérence transactionnelle forte entre ventes, stocks, caisse et comptabilité ;
- déploiement Linux/Nginx unique, plus simple à maintenir ;
- isolation des données assurée par le code et la base, pas par la séparation des services ;
- les modules seront découpés par domaines (`Domain\Sales`, `Domain\Stocks`, …) avec des frontières explicites.

Les modules ne seront pas créés tant que leur phase n’est pas entamée, afin de garder une base propre et vérifiable.

## 1.3 Multi-tenancy

Choix : **base partagée, schéma partagé, colonne `tenant_id`** sur toutes les tables métier.

- `TenantContext` est un singleton *scoped* : remis à zéro entre requêtes, compatible Octane.
- `BelongsToTenant` applique trois règles :
  1. lecture : scope global filtrant `tenant_id` ;
  2. écriture : `tenant_id` rempli automatiquement depuis le contexte ;
  3. modification : `tenant_id` immuable après création.
- Toute requête sans contexte lève `TenantContextMissingException`, sauf `TenantContext::bypass()` explicite (seeders, tâches système).
- Les tables de jointure sensibles utilisent des **clés étrangères composites** incluant `tenant_id` : une affectation ne peut pas référencer un établissement ou un rôle d’une autre entreprise, même par SQL direct.
- La résolution du tenant actif se fait dans `ResolveTenant` : session → membership actif → établissement accessible. Une entreprise suspendue ou sans établissement accessible produit une erreur 403 Inertia.
- Le changement d’entreprise réinitialise l’établissement actif ; le changement d’établissement vérifie `canAccessEstablishment()` côté serveur.

Contre-partie assumée : la discipline de code est plus exigeante qu’avec des bases séparées. Elle est compensée par les tests d’isolation et par les contraintes SQL.

## 1.4 Authentification et autorisations

- **Web** : garde `web` (session), login rate-limité (5 tentatives / 60 s par défaut), `EnsureUserIsActive` déconnecte les comptes suspendus.
- **API** : `auth:sanctum` sur `/api/v1/me` ; `/api/v1/health` reste public pour les sondes.
- **RBAC personnalisé** : `roles` et `permissions` par tenant, affectations dans `user_establishment_roles` (utilisateur · établissement · rôle).
- `User::hasPermission($slug, $establishment)` vérifie le rôle dans le périmètre courant. Les propriétaires et les administrateurs plateforme sont autorisés par principe, mais restent soumis au contexte tenant.
- Les permissions sont transmises au frontend uniquement pour masquer/afficher la navigation ; **chaque page est de nouveau protégée par le middleware `permission:`** côté serveur.
- Catalogue : 46 permissions, 9 rôles système. Les 8 profils opérationnels demandés sont couverts par `owner` (administrateur entreprise), `manager` (gérant), `shift_supervisor`, `waiter`, `chef`, `bartender`, `cashier` et `stock_manager` (magasinier) ; `accountant` reste disponible pour les finances. L’administrateur plateforme reste hors tenant via `is_platform_admin`.

## 1.5 Audit et immuabilité

- `AuditLogger` écrit dans `audit_logs` avec acteur, action, sujet, métadonnées, IP, user-agent et `request_id` UUID.
- Le modèle interdit `update` et `delete` : le journal est *append-only*.
- Les connexions, déconnexions, changements d’entreprise et d’établissement sont déjà journalisés.
- Les ventes validées sont immuables depuis la Phase 9 ; les remboursements sont des écritures compensatoires, pas des suppressions.

## 1.6 Données métier et transactions

Règles arrêtées dès maintenant, applicables aux phases suivantes :

- montants stockés en **entiers mineurs** (`DECIMAL` pour les quantités), devise par défaut **XOF**, 0 décimale ;
- fuseau par défaut **Africa/Abidjan**, chaque établissement pouvant le surcharger ;
- toute opération stock ↔ vente ↔ caisse s’exécute dans `DB::transaction()` avec `lockForUpdate()` sur les lignes concernées ;
- stock négatif interdit : contrainte SQL `CHECK (quantity >= 0)` + vérification applicative ;
- chaque mouvement de stock possède une pièce justificative (achat, inventaire, transfert, vente, ajustement) ;
- les instantanés historiques (prix, recette, établissement) sont copiés dans les pièces, jamais recalculés rétroactivement.

## 1.7 Frontend

- Inertia + Vue 3 avec rendu côté serveur des props : pas d’API critique pour les écrans principaux.
- Pages résolues depuis `resources/js/pages` en minuscules (`app.ts`), malgré la convention par défaut de Boost.
- Design system local : `AppButton`, `AppCard`, `AppBadge`, `AppInput`, `AppSelect`, `AppDropdown`, `PageHeader`, `StatCard`, `EmptyState`, `FlashToasts`.
- Aucun bouton décoratif : chaque action appelle une route réelle ou un filtre réel.
- Thème clair/sombre persistant via `useTheme`, navigation responsive, skip-link, états vides et messages flash.
- Les URL de navigation utilisent des chemins absolus cohérents avec les routes nommées serveur.

## 1.8 Hors ligne et synchronisation (Phase 11 du nouveau découpage)

Le protocole est fixé et livré sans refonte du modèle de données :

- chaque vente hors ligne reçoit un `UUID v4` généré côté client (`crypto.randomUUID()` avec repli) et sert de clé d’idempotence serveur, protégée par `UNIQUE (tenant_id, idempotency_key)` ;
- statut local `pending` jusqu’à confirmation serveur, puis `synced`, `conflict` ou `failed` ; la vente synchronisée reste `draft` côté serveur avec `source = 'offline'` ;
- la resynchronisation rejoue la file dans l’ordre, revérifie prix, droits, contexte tenant/établissement et dérive d’horloge ; le serveur recalcule tous les montants via `PriceService` ;
- conflits résolus par règle explicite : prix divergent → `409` tracé dans `sync_events` et notifié, stock insuffisant → vente rejetée et signalée, jamais de stock négatif ; un rejeu avec la même clé permet de corriger le conflit ;
- PWA/IndexedDB stocke la file d’attente et un catalogue plat, pas le référentiel complet ; aucun page HTML authentifiée n’est mise en cache par le Service Worker.

## 1.9 Infrastructure

- Dev local : MySQL sur 3307, cache/session/queue `database` (Redis non installé localement).
- Prod : Redis pour cache/session/queue, MySQL 8.4, S3 pour les pièces jointes, Nginx + PHP-FPM, HTTPS obligatoire.
- `.env.example` décrit la configuration de production ; `.env` local reste non versionné.
- Health checks : `GET /api/v1/health` exécute seulement `select 1` pour la sonde ; `SystemHealth` fournit les diagnostics complets (DB, cache, filesystem, stockage, configuration, fuseau) via `/system` et le tableau de bord.

## 1.10 Découpage adopté et points différés

- Le projet suit désormais le découpage en **12 phases** du cahier des charges final. L’ancien découpage en 16 phases est conservé dans `07-roadmap.md` à titre de correspondance ; aucun code existant n’a été détruit.
- Le socle de 59 tables est livré. Une extension versionnée de 17 tables couvre les tables de service, le routing cuisine/bar, les documents, les imprimantes, les notifications et les allocations de paiement (voir `02-schema-corrections.md`).
- Les Phases 4 et 5 sont validées : paramètres résolus établissement → entreprise → global, postes, imprimantes, indicateurs et notifications au tableau de bord, puis catalogue, prix historisés, recettes versionnées et disponibilité calculée. La Phase 6 est validée : stocks signés/idempotents, lots FIFO, inventaires, transferts, fournisseurs et achats valorisés. La Phase 7 est validée : plan de salle, commandes, réservation de stock et division d’addition. La Phase 8 est validée : bons de préparation routés vers cuisine/bar, statuts et temps écoulé calculé côté serveur. La Phase 9 est validée : caisse, paiements mixtes, documents numérotés et remboursements compensatoires. La Phase 10 est validée : dossiers employés, pointage/corrections immuables et rapports matérialisés depuis pièces horodatées. La Phase 11 est validée : notifications actives, PWA et synchronisation hors connexion idempotente ; la Phase 12 est validée le 27 novembre 2026 (démonstration navigateur jouée, audit corrigé et re-vérifié).
- Le temps réel repose sur le polling Inertia v3 (`usePoll` 5 s, `mode: 'rest'`, `background: 'pause'`) depuis la Phase 7, confirmé en Phase 8. Aucune dépendance WebSocket n’a été installée ; les options Reverb/Soketi sont écartées pour les phases livrées.
- L’interface PWA, le Service Worker et le modèle de conflits détaillé sont livrés et vérifiés en Phase 11, sans dépendance ajoutée ni WebSocket.
- Les intégrations Mobile Money et carte bancaire restent bloquées par l’absence de prestataire et d’identifiants : la structure `pending` est appliquée et ces paiements ne sont jamais comptés comme encaissés ; aucune confirmation réelle n’est simulée.
- Les règles fiscales/TVA propres à chaque pays d’expansion resteront configurables par tenant.

## 1.11 Phase 5 — catalogue, prix et recettes

- Le catalogue reste implémenté avec `DB::table()` et des services dédiés, comme les phases précédentes : aucun modèle Eloquent supplémentaire n’a été introduit pour respecter l’architecture existante.
- `PriceService::resolve()` applique la priorité variante exacte > produit, établissement exact > entreprise, date d’effet décroissante. Les prédicats SQL sur colonnes nullable utilisent `whereNull()`, et `CatalogKeys::priceScopeKey()` garantit une unicité déterministe y compris pour les portées globales.
- `RecipeService` conserve une seule version active par recette. La publication calcule le coût à partir des ingrédients, figé dans `recipe_snapshots` avec un hash SHA-256 ; une modification ultérieure ne peut pas réécrire l’instantané référencé par une vente.
- `AvailabilityService` combine dérogation manuelle, produit service, recette active et stock direct, en déduisant les quantités réservées. `assertOrderable()` fournit le garde-fou réutilisable par les futures commandes et ventes.
- `sale_items.recipe_snapshot_id` est désormais une FK composite vers l’instantané ; le `down()` SQLite reconstruit la table avec `dropForeign()` car SQLite ne conserve pas de nom pour une contrainte ajoutée par `ALTER TABLE`.
- Les contrôleurs `CatalogController` et `RecipeController` appliquent les permissions et le filtrage `tenant_id` sur chaque écriture, avec audit des opérations sensibles. Les écrans Inertia correspondants utilisent les composants du design system existant.

## 1.12 Phase 6 — stock, inventaires, transferts et achats

- La 28e migration n’ajoute aucune table : elle étend `stock_levels`, `stock_movements`, `stock_lots`, `inventory_sessions`, `inventory_counts`, `transfers`, `transfer_items`, `purchase_orders`, `purchase_order_items`, `purchase_receipts` et `purchase_receipt_items` avec `variant_key`, `idempotency_key`, coûts et contraintes. Le total reste **78 tables métier**.
- `stock_levels.variant_key` est backfillée par `COALESCE(CAST(variant_id AS CHAR), '')` : l’unicité `(tenant_id, establishment_id, product_id, unit_id, variant_key)` distingue enfin les variantes sans dépendre du comportement SQL des `NULL`.
- `StockMovementService` est le point d’entrée unique : mouvements signés, `source_type/source_id/reference` obligatoires, clé `idempotency_key` unique par tenant, verrou `lockForUpdate()` sur le niveau, lots consommés FIFO et refus de toute quantité négative avant même le `CHECK` SQL.
- `StockValuationService` calcule le coût FIFO des lots, avec repli sur `product_prices.cost_minor`. Les réceptions fournisseur propagent leur coût d’achat au lot ; aucun prix ou recette passé n’est réécrit, les corrections passent par des écritures compensatoires.
- `InventoryService`, `TransferService` et `PurchaseService` composent le service de mouvement : inventaire théorique/constaté clôturé par ajustement signé, expédition/réception partielle atomique, commande/réception fournisseur avec coût et lot.
- Les contrôleurs `StockController`, `InventoryController`, `TransferController`, `SupplierController` et `PurchaseController` filtrent chaque lecture et écriture par `tenant_id`, auditionnent les opérations sensibles et traduisent les exceptions métier en erreurs de validation HTTP.
- Les cinq écrans Inertia sont ajoutés sous « Exploitation » avec les composants existants. Leurs liens sont filtrés côté client par `can()`, mais chaque route est de nouveau protégée côté serveur par `permission:`. Le catalogue reste figé à **46 permissions / 9 rôles**.
- `StockConcurrencyTest` désactive volontairement la transaction PHPUnit pour que deux sous-processus `artisan tinker` voient les mêmes données commitées ; son `tearDown()` exécute `migrate:fresh` sur MySQL pour que ces données ne contaminent pas la suite.

## 1.13 Phase 8 — interfaces cuisine et bar

- La 30e migration `2026_11_27_120000_add_phase_eight_preparation_rules` ajoute un index `(tenant_id, order_id)` et 4 `CHECK` sur les statuts et la chronologie des bons. Aucune table n’est créée : le total reste **78 tables métier**, avec **46 permissions / 9 rôles** inchangés.
- `StationTicketService` est le point d’entrée unique : `station_tickets` est la source de vérité des écrans de préparation, le routage utilise `product_stations` et `preparation_stations` actives filtrées par `tenant_id`/`establishment_id`, avec repli sur le premier poste `kitchen`, un bon par poste et par commande, et une numérotation `BON` via `document_sequences`.
- Les statuts sont figés : `new`, `pending`, `preparing`, `ready`, `handed`, `cancelled`. Le temps écoulé est calculé côté serveur depuis `received_at` jusqu’à `ready_at`/`handed_at`/maintenant, puis rafraîchi par polling 5 s. Les transitions sont auditées et le miroir `kitchen_tickets` n’est écrit que pour les bons `kitchen`.
- `OrderService` appelle `syncForOrder()` à côté de `syncKitchenTicket()` : un bon prêt rend la commande visible comme prête pour le serveur, sans jamais réécrire le statut piloté par `OrderService`.
- `PreparationController` sert `/kitchen` et `/bar` sous `kitchen.manage` / `bar.manage`, avec contrôle du `kind` et `abort(404)` hors contexte. L’écran Inertia `Preparation/Index.vue` et la vue `/orders` utilisent `usePoll(5000, () => ({ only: [...] }), { mode: 'rest', background: 'pause' })` : aucun WebSocket.
- Gate technique : suite dédiée **13 tests / 130 assertions**, suite complète **147 tests / 1437 assertions** sur MySQL 8.4.9 (moteur imposé par `ALTER TABLE ... ADD CONSTRAINT`). `migrate:fresh --seed`, rollback + `migrate`, deux rejeux du seeder, `pint`, `typecheck` et `build` verts. Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 9 (caisse, paiements et tickets) est ouverte.

## 1.14 Phase 9 — caisse, paiements et tickets

- La 31e migration `2026_11_27_130000_add_phase_nine_checkout_rules` n’ajoute aucune table : elle pose 18 `CHECK`, 6 index de contexte et une colonne générée `cash_sessions.open_establishment_id` (`STORED` sur MySQL) dont l’unicité `(tenant_id, open_establishment_id)` interdit deux sessions ouvertes dans le même établissement. Le total reste **78 tables métier** et le catalogue reste figé à **46 permissions / 9 rôles**.
- `SaleCheckoutService` est le point d’entrée unique de la validation : `DB::transaction()` et `lockForUpdate()` sur la vente, recalcul serveur de `subtotal + tax - discount`, somme des paiements strictement égale au total, remise plafonnée à 10 % avec motif et autorisation `sales.refund`, puis création du reçu `RCP-`. La méthode est idempotente sur `validated`/`refunded` : aucun paiement, mouvement ou document supplémentaire n’est créé lors d’un rejeu.
- Seul le paiement `cash` est `confirmed` et alimente la session via `CashSessionService::recordMovement()`. Les paiements `card` et `mobile_money` restent `pending`, y compris dans `mobile_money_payments`, et sont exclus de `confirmed_minor` : aucune confirmation n’est simulée sans prestataire réel.
- `CashSessionService` impose une session ouverte par établissement dans le service et en base. Les références `CS-` utilisent `document_sequences` sur le premier établissement du tenant, car `cash_sessions.reference` est unique par tenant alors que les séquences sont scopées par établissement. La clôture calcule `counted_balance - theoretical_balance` sans jamais réécrire les mouvements.
- La consommation de stock est différée jusqu’à la validation : `StockMovementService` libère la réservation enregistrée dans `orders.stock_reservation_details` puis écrit une sortie signée avec une clé d’idempotence dérivée de la ligne de vente et de l’index du détail. Le stock ne devient jamais négatif.
- `RefundService` n’efface ni ne modifie la vente validée : il cumule des remboursements compensatoires plafonnés au total initial, crée une écriture `out` en caisse pour les espèces confirmées, émet un document `RMB-` dont le numéro est réutilisé pour le document (un seul incrément de séquence), puis passe la vente à `refunded` seulement si le solde est entièrement remboursé.
- `DocumentService` centralise la numérotation par `(tenant_id, establishment_id, type, year)` avec verrou, matérialise les documents et génère un PDF 1.4 minimal sans dépendance tierce. `PrintingService` crée uniquement des `print_jobs` à `queued` : sans pilote réel, le PDF téléchargeable reste le secours permanent.
- Les contrôleurs `CashController`, `SaleController` et `DocumentController` filtrent tout par `tenant_id`/`establishment_id` et renvoient `abort(404)` hors périmètre. Les écrans Inertia `Cash/Index.vue`, `Sales/Index.vue` et `Documents/Index.vue` utilisent le polling Inertia v3 à 5 s en mode `rest` avec pause en arrière-plan : aucun WebSocket n’est installé.
- Gate technique : suite dédiée **15 tests / 174 assertions** ; suite complète **162 tests / 1611 assertions** sur MySQL 8.4.9. `migrate:fresh --seed`, `migrate:rollback --step=1`, `migrate`, deux rejeux du seeder, `pint`, `typecheck` et `build` verts.
- Démonstration navigateur : `cashier@resto.test` a validé `VTE-DEMO-0002` à 500 espèces confirmés + 300 Mobile Money `pending` dans `CS-2026-00001` (solde théorique 11 300 ; les 300 `pending` ne sont pas encaissés), consulté les PDF et files d’impression ; `/documents/2/pdf` a répondu `200` en `application/pdf` avec `inline; filename="RCP-2026-00002.pdf"` et les jobs sont restés `queued` avec 0 tentative. `manager@resto.test` a vu le refus « Un paiement non confirmé ne peut pas être remboursé. » puis enregistré un remboursement compensatoire de 200 sur espèces : vente `Validée`, document `RMB-2026-00002`, sortie de caisse de 200 et solde 11 100. `owner@resto.test` a basculé vers Plateau, clôturé `CS-2026-00001` avec `difference_minor = 0` puis ouvert `CS-2026-00002` avec 10 000 de fond, confirmant l’unicité de la session ouverte. Aucune erreur console. Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 9 est close ; la Phase 10 (Employés et rapports) est ouverte.

## 1.15 Phase 10 — employés, pointage et rapports traçables ✅ validée

- La 32e migration `2026_11_27_140000_add_phase_ten_people_rules` crée `attendance_corrections` avec clé `(tenant_id, idempotency_key)`, FK composites `(attendance_id, tenant_id)`, `(employee_id, tenant_id)`, `(establishment_id, tenant_id)`, motif d’au moins 5 caractères et `delta_minutes = new_worked_minutes - previous_worked_minutes`. Elle ajoute 8 `CHECK`, les index de contexte sur `employees`, `attendances` et `documents`, et étend le type `documents` à `report`. Le total courant passe à **79 tables métier** sur **32 migrations** (`SHOW TABLES` : 87 tables, dont 8 tables Laravel exclues). Le catalogue reste figé à **46 permissions / 9 rôles**.
- `EmployeeService` impose un matricule unique par tenant, un statut `active`/`inactive`, des dates d’embauche/départ cohérentes et un utilisateur rattaché appartenant au même tenant. Chaque création et mise à jour est auditée avec valeurs avant/après.
- `AttendanceService` garantit une seule présence par employé et par jour dans le contexte `tenant_id`/`establishment_id`. Entrée, sortie et absence sont verrouillées par `lockForUpdate()` et auditées. `correct()` n’écrase pas l’historique : il insère une pièce dans `attendance_corrections` avec motif, écart et clé d’idempotence, puis met à jour `worked_minutes`. Un rejeu de la même clé ne crée ni seconde correction ni écriture d’audit supplémentaire.
- `ReportService` est le seul point d’entrée des rapports `sales`, `margins`, `stocks`, `cash` et `purchases`. Il reconstruit chaque ligne depuis des pièces horodatées : `sales.validated_at`, `payments`, `refunds.processed_at`, `stock_movements` signés, `cash_movements` et sessions `closed`, `purchase_receipts.received_at`. Le résultat est matérialisé dans `documents` type `report` avec préfixe `RPT-`, lignes, totaux et liste de sources, puis audité par `report.generated`.
- Aucun total n’est lu depuis un état mutable : `stock_levels`, `stock_lots`, `cash_sessions.theoretical_balance_minor`, `treasury_accounts.current_balance_minor`, `recipe_versions.cost_minor` et `product_prices.cost_minor` sont exclus. Les marges utilisent uniquement `recipe_snapshots.cost_minor`, `yield_quantity` et `ingredients_hash` ; une ligne sans `recipe_snapshot_id` est signalée « Marge non calculable / pièce manquante » avec `total_minor: null`, jamais avec un coût courant.
- `DocumentService` rend les métadonnées de rapport en PDF 1.4 sans dépendance tierce ; `DocumentController` sert `/documents/{document}/pdf`. Les contrôleurs `EmployeeController`, `AttendanceController` et `ReportController` filtrent tout par `tenant_id`/`establishment_id` et renvoient `abort(404)` hors périmètre. Les routes utilisent uniquement `employees.view/manage`, `attendance.manage` et `reports.view`. Les écrans Inertia `Employees/Index.vue`, `Attendance/Index.vue` et `Reports/Index.vue` sont ajoutés à la navigation sans WebSocket.
- Gate technique : suite dédiée **16 tests / 191 assertions** (`PhaseTenSchemaTest`, `PhaseTenHttpTest`, `EmployeeServiceTest`, `AttendanceServiceTest`, `ReportServiceTest`) ; suite complète **178 tests / 1802 assertions** sur MySQL 8.4.9. Chaque chiffre est traçable à une pièce immuable ; aucun chiffre n’est recalculé depuis un état mutable. `migrate:fresh --seed`, `migrate:rollback --step=1`, `migrate`, deux rejeux du seeder, `pint`, `typecheck` et `build` verts.
- Démonstration navigateur : `manager@resto.test` bascule vers `Le Baobab — Plateau` puis vérifie `/employees` (2 dossiers, 2 actifs), `/attendance?date=2026-01-07` (1 présent à 495 min, 1 absent, correction `480 → 495`, écart `+15`, clé `demo:attendance:0001`) et `/reports`. La génération `sales` produit `RPT-2026-00002` (document `3`) : brut/déclaré/total `800 F CFA`, confirmé `500 F CFA`, pending `300 F CFA`, remboursé `0 F CFA`, sources `sale:VTE-DEMO-0001`, `payment:1`, `payment:2`. `/documents/3/pdf` répond `200` en `application/pdf` avec `inline; filename="RPT-2026-00002.pdf"`. Après la démonstration, l’affichage des montants mineurs a été corrigé dans `Reports/Index.vue` (`formatCurrency()` reçoit la valeur `*_minor` telle quelle et `total_minor` est libellé « Total ») ; `typecheck` et `build` ont été rejoués. Aucun message console warning/error. Validation utilisateur reçue le 27 novembre 2026 : « Valider et continuer ». La Phase 10 est close ; la Phase 11 s’ouvre.

## 1.16 Phase 11 — notifications et synchronisation hors connexion ✅ validée

- La 33e migration `2026_11_27_150000_add_phase_eleven_notification_sync_rules.php` n’ajoute aucune table : elle pose `notifications.dedupe_key` unique par tenant, quatre index de contexte, `sales.source`/`sales.client_created_at` et 5 `CHECK` (`notifications_type_valid`, `notification_preferences_type_valid`, `notification_preferences_channel_valid`, `sync_events_status_valid`, `sales_source_valid`), réversibles sur SQLite et MySQL. Le total reste **79 tables métier** et passe à **33 migrations** ; `SHOW TABLES` renvoie toujours 87 tables, dont 8 tables Laravel exclues. Catalogue figé : **46 permissions / 9 rôles**.
- `NotificationService::emit()` déduplique par utilisateur avec une clé suffixée `:{userId}` et respecte `notification_preferences` (préférence absente = activée) ; aucun e-mail, SMS ou push n’est simulé. `AlertService::scan()` matérialise les alertes depuis la configuration `resto.alerts` : 20 min de retard de commande, 5 unités de stock faible, 12 h de session caisse ouverte. `OrderService` émet `order_ready` lors du passage à `ready`.
- `NotificationController` expose la liste, les préférences et `markRead` ; l’écran `Notifications/Index.vue` utilise le polling Inertia v3 à 5 s en mode `rest` avec pause en arrière-plan. `AppLayout.vue` ajoute les liens « Notifications » (Pilotage) et « Mode hors ligne » (Service).
- `ResolveApiTenant` rejette les en-têtes `X-Tenant-Id`/`X-Establishment-Id` absents (`400`) ou hors périmètre (`404`). `SyncController` exige Sanctum et `sales.create`, puis délègue à `SyncService::replaySale()` dans une transaction. `SyncConflictException` traduit les divergences en `409` avec `conflicts` et `idempotency_key`.
- `SyncService` crée une vente `draft` avec `source = 'offline'`, `idempotency_key = UUID client` et `client_created_at` ; un rejeu avec la même clé renvoie `200` et `replayed: true` sans créer de ligne, de paiement ni de mouvement de stock. Un UUID déjà rattaché à une autre clé reste un conflit ; un conflit de prix peut être corrigé en rejouant la même clé. `sync_events` passe de `synced` à `conflict` et `sync_error` est notifié une seule fois.
- PWA sans nouvelle dépendance : `public/manifest.webmanifest`, icônes PNG 192/512, `public/sw.js` (navigation `network-first`, repli `public/offline.html`, cache des assets `/build/`, `/icons/`, manifeste et favicon uniquement), enregistrement conditionné à `import.meta.env.PROD`. `resources/js/offline/{uuid,database,queue}.ts` fournit UUID natif, IndexedDB et file d’attente ; `cacheCatalog()` copie les produits en objets plats avant `put()` pour éviter l’erreur de clonage des proxies Vue.
- Gate : la même vente envoyée deux fois ne crée qu’une vente ; `sales=3`, `sync_events=3`, `sale_items=3`, stock `qty = 17.000`, `reserved = 0.000` après la démonstration. Le brouillon corrompu renvoie `409` avec « Conflit détecté — client : 1 / serveur : 800 ».
- Suite dédiée **15 tests / 139 assertions** (`PhaseElevenSchemaTest`, `PhaseElevenNotificationTest`, `PhaseElevenSyncTest`) ; suite complète **193 tests / 1941 assertions** sur MySQL 8.4.9. `migrate:fresh --seed`, rollback puis `migrate`, `pint`, `typecheck` et `build` verts. Aucune erreur applicative en console ; seul le `409` attendu est journalisé par le navigateur. Validation utilisateur reçue le 27 novembre 2026 : « Oui, ouvrir Phase 12 ». La Phase 11 est close.

## 1.17 Phase 12 — sécurité, concurrence et déploiement ✅ validée

- La 34e migration `2026_11_27_160000_add_phase_twelve_security_rules.php` ajoute `users.mfa_secret` (chiffré, `hidden` dans le modèle), `mfa_enabled_at`, `mfa_last_used_at` et la table `mfa_recovery_codes` (hash unique par utilisateur, usage unique). Le total passe à **80 tables métier / 34 migrations** (`SHOW TABLES` : 88 tables). Le catalogue reste figé à **46 permissions / 9 rôles**, vérifié par test.
- `MfaService` implémente TOTP RFC 6238 sans dépendance : fenêtre ±1 période de 30 s, secret chiffré avec la clé applicative, codes de récupération hachés et consommés atomiquement. L’inscription exige le mot de passe ; la régénération des codes exige un TOTP actuel et le mot de passe. `EnsureMfaVerified` protège les pages web **et** les routes API, redirige vers `/mfa/setup` ou `/mfa/challenge` et renvoie `403 { mfa_required: true }` aux requêtes JSON. `RESTO_ENFORCE_MFA` est évalué dans tous les environnements (défaut `false`) pour `owner` et `is_platform_admin` ; aucun rôle `admin` n’existe. Activer/désactiver la MFA révoque les jetons existants.
- `TokenController` expose création, liste et révocation des jetons Sanctum sous `/api/v1/tokens`, uniquement depuis une session web de première partie MFA-vérifiée. Les portées demandées sont filtrées par `User::hasPermission()` et le marqueur interne `mfa-verified` est ajouté aux jetons créés ; un bearer token ne peut pas gérer les jetons. `SyncController` exige `sales.create` pour les bearer tokens. `config/sanctum.php` fixe l’expiration à 43 200 minutes et un préfixe `resto_`. Création et révocation sont auditées, aucun secret n’est renvoyé par la liste.
- Les limiteurs `api`, `sync` et `mfa` sont définis dans `AppServiceProvider::boot()` (les enregistrer dans `bootstrap/app.php` échoue car la façade n’y est pas initialisée) ; `login` est appliqué dans `LoginRequest`. `SecurityHeaders` applique les en-têtes globalement et retire `X-Powered-By` ; HSTS dépend de HTTPS + production. `TrustConfiguredProxies` lit `TRUSTED_PROXIES` depuis la configuration à chaque requête (sans repli `*`), valide l’hôte et refuse les hôtes externes ; `CORS_ALLOWED_ORIGINS` est explicite.
- `BackupCrypto` chiffre les dumps MySQL avec AES-256-CBC + PBKDF2-SHA256 (100 000 itérations) + HMAC-SHA256 + checksum, via l’extension OpenSSL de PHP : aucun binaire `openssl` n’est nécessaire. `resto:backup` et `resto:restore` vérifient l’intégrité avant suppression, créent une sauvegarde de sécurité `pre-restore-*`, puis contrôlent tables, migrations et utilisateurs. La restauration a été réellement exécutée et vérifiée sur une base avec table sonde.
- Un test de concurrence a révélé une race à la première insertion de séquence : `DocumentService::nextNumber()` utilise désormais `insertOrIgnore()` suivi de `lockForUpdate()`, et `StationTicketService` délègue sa numérotation au service central. Les 3 tests MySQL valident numéros distincts, clôture caisse unique et rejeu hors ligne unique.
- Suite dédiée **41 tests / 270 assertions** ; suite complète **234 tests / 2211 assertions** sur MySQL 8.4.9. `pint`, `typecheck` et `build` verts. Runbook (`docs/08-runbook.md`) et guide utilisateur (`docs/09-guide-utilisateur.md`) livrés.
- Démonstration navigateur : `/mfa/setup` puis `/mfa/challenge` avec `owner@resto.test`, TOTP vérifié, 8 codes de récupération affichés, audit `auth.mfa_enabled`/`auth.mfa_verified`. Tokens : `GET/POST/GET/DELETE /api/v1/tokens` et `GET /api/v1/me` en Bearer, sans erreur console. La MFA est désactivée après la démo pour préserver les comptes de démonstration. Checklist sécurité validée ; validation utilisateur reçue le 27 novembre 2026 (« Valider et clore »), Phase 12 close.
