# 2. Schéma complet et corrections (Phase 2)

**Statut : Phase 2 validée ; schéma étendu jusqu’à la Phase 12.** Ce document est le journal de décisions du schéma : il remplace le plan de corrections de la Phase 1 par l’état réellement migré et vérifié.

## 2.1 Périmètre livré

- **59 tables métier de socle** présentes sur MySQL 8.4.9 et SQLite 3.54.1.
- **47 nouvelles tables** réparties dans **12 migrations de domaine**, plus une 13e migration qui ajoute **16 contraintes `CHECK`** sans créer de table.
- **17 tables d’extension** ajoutées ensuite par 2 migrations supplémentaires pour couvrir les exigences du cahier des charges à 12 phases ;
- **2 tables Phase 5** ajoutées par la migration `2026_11_26_194408_add_phase_five_catalog_rules` : total désormais **78 tables métier**.
- La **28e migration Phase 6** n’ajoute aucune table : elle ne fait qu’étendre les tables de stock, d’inventaire, de transfert et d’achat avec `variant_key`, idempotence, coûts et contraintes (voir §2.10). Le total reste **78 tables métier**.
- La **32e migration Phase 10** crée `attendance_corrections` (motif, `delta_minutes`, clé d’idempotence `(tenant_id, idempotency_key)`, FK composites) et étend le type `documents` à `report`, avec 8 `CHECK` et des index de contexte. Le total passe à **79 tables métier**.
- La **33e migration Phase 11** n’ajoute aucune table : elle ajoute `notifications.dedupe_key`, quatre index de contexte, `sales.source`/`sales.client_created_at` et 5 `CHECK`. Le total reste **79 tables métier** sur **33 migrations**.
- La **34e migration Phase 12** crée `mfa_recovery_codes` et étend `users` avec le secret TOTP et ses horodatages. Le total courant passe à **80 tables métier** sur **34 migrations** ; `SHOW TABLES` renvoie 88 tables, dont 8 tables Laravel exclues du comptage.
- Aucun modèle Eloquent, contrôleur ni écran n’a été ajouté pour les 47 nouvelles tables : la Phase 2 reste une phase de schéma, de référentiels et de tests.
- Les tables Laravel (`cache`, `cache_locks`, `failed_jobs`, `job_batches`, `jobs`, `migrations`, `password_reset_tokens`, `sessions`) ne comptent pas dans les 59 tables métier.

Ordre d’exécution : référentiels → catalogue → stock → inventaires/transferts → achats → recettes → commandes → ventes → caisse → finances → personnel → abonnement/synchronisation → contraintes finales.

## 2.2 Cartographie du socle (59 tables)

### Tables globales (12)

Elles n’ont pas de `tenant_id` : identité plateforme, référentiels partagés et tokens d’API.

`users`, `tenants`, `permissions`, `personal_access_tokens`, `countries`, `currencies`, `exchange_rates`, `timezones`, `units`, `unit_conversions`, `tax_rates`, `plans`.

### Tables isolées par `tenant_id` (47)

| Domaine | Tables |
| --- | --- |
| Socle entreprise | `establishments`, `tenant_users`, `roles`, `role_permissions`, `user_establishment_roles`, `tenant_settings`, `establishment_settings`, `audit_logs` |
| Catalogue | `categories`, `products`, `product_variants`, `product_prices` |
| Fournisseurs et stock | `suppliers`, `stock_levels`, `stock_lots`, `stock_movements` |
| Inventaires et transferts | `inventory_sessions`, `inventory_counts`, `transfers`, `transfer_items` |
| Achats | `purchase_orders`, `purchase_order_items`, `purchase_receipts`, `purchase_receipt_items` |
| Recettes et production | `recipes`, `recipe_versions`, `recipe_items`, `production_orders` |
| Commandes et cuisine | `orders`, `order_items`, `kitchen_tickets` |
| Ventes et paiements | `sales`, `sale_items`, `payments`, `refunds` |
| Caisse | `cash_sessions`, `cash_movements` |
| Finances | `expense_categories`, `expenses`, `treasury_accounts`, `treasury_transactions` |
| Personnel | `employees`, `attendances` |
| Intégrations et abonnement | `mobile_money_payments`, `devices`, `sync_events`, `subscription_invoices` |

`audit_logs.tenant_id` reste nullable : une connexion est journalisée avant la résolution du tenant. Toutes les autres tables métier exigent un tenant.

## 2.3 Règles portées par le schéma

- **Montants** : `BIGINT` en plus petite unité monétaire, jamais `FLOAT`/`DOUBLE`. XOF à 0 décimale, exposant configurable dans `config/resto.php`.
- **Historique monétaire** : `sales`, `purchase_orders`, `purchase_receipts`, `expenses` et `refunds` portent `currency_code` et `exchange_rate`.
- **Ventes immuables** : pas de `softDeletes` sur `sales`; les corrections passent par `refunds`. `sale_items` conserve `product_name`, `unit_price`, `tax_rate` et `recipe_snapshot_id`.
- **Idempotence** : `UNIQUE (tenant_id, idempotency_key)` sur `sales` et sur `sync_events`.
- **Stock** : `UNIQUE (tenant_id, establishment_id, product_id, unit_id, variant_key)` sur `stock_levels` depuis la Phase 6, quantités non négatives, chaque mouvement porte sa pièce justificative et une `idempotency_key` unique par tenant.
- **Caisse** : `UNIQUE (tenant_id, establishment_id, opened_by, opened_at)` sur `cash_sessions`; les mouvements sont justifiés et l’écart reste visible.
- **FK composites** : les tables enfants référencent `(id, tenant_id)` du parent, ce qui rend une affectation cross-tenant impossible même en SQL direct.
- **Index de volume** : `(tenant_id, created_at)` sur `sales`, `payments` et `audit_logs`, en plus des index métier.
- **Pièces comptables** : `restrictOnDelete()` au lieu de `cascadeOnDelete()`; annulation par statut, jamais par suppression.

## 2.4 Corrections appliquées pendant la Phase 2

| Correction | Raison |
| --- | --- |
| `tenant_id` ajouté à `role_permissions`, FK composite `(role_id, tenant_id)` vers `roles` | une attribution de permission ne peut pas traverser deux entreprises |
| `Role::permissions()` utilise `withPivot('tenant_id')`; écritures via `syncWithPivotValues()` | le pivot est renseigné sans valeur `null` |
| `UNIQUE (id, tenant_id)` sur les tables référencées | prérequis des FK composites sur SQLite et MySQL |
| `stock_levels_scope_unique` sans `variant_id` (Phase 2) | unicité portable initiale ; remplacée en Phase 6 par `stock_levels_scope_variant_unique`, qui inclut `variant_key` backfillée et distingue les variantes |
| `stock_lots.lot_number` avec défaut `''` | unicité fonctionnelle même sans lot fourni |
| `payments.provider_reference` nullable | référence indisponible tant que le prestataire n’a pas répondu |
| `inventory_counts.difference_quantity` signé | un écart constaté peut être négatif ou positif |
| `exchange_rate` sur toutes les pièces | conservation du taux au moment de l’écriture |
| `tax_rate` et `recipe_snapshot_id` sur `sale_items` | instantané fiscal et recette après modification du catalogue |
| `cash_sessions_opening_unique` | deux ouvertures concurrentes de la même session bloquées |
| `unsignedDecimal()` remplacé par `decimal()->unsigned()` | rendu SQL stable sur les deux moteurs |
| Index `(tenant_id, created_at)` sur ventes/paiements | requêtes de rapport et de rapprochement |
| Index `users_uuid_unique`, `status`, `is_platform_admin` supprimés avant `dropColumn()` dans le `down()` | rollback SQLite complet réversible |
| Commentaires PHP corrigés en UTF-8 | évite les mojibake dans les migrations |
| Contraintes `CHECK` isolées dans `2026_11_26_175018_add_phase_two_check_constraints.php` | `down()` porte `DROP CONSTRAINT` sur SQLite et `DROP CHECK` sur MySQL |

Les 16 `CHECK` couvrent : quantités de stock/lots/inventaire non négatives, quantités de lignes de commande/vente non négatives, totaux de vente non négatifs, montants de paiement/remboursement/mouvement/dépense/trésorerie non négatifs, taux de change et facteurs de conversion strictement positifs, pourcentage de TVA entre 0 et 100.

## 2.5 Référentiels semés

`ReferenceDataSeeder` est idempotent et enchaîné avant `PermissionSeeder` et `DemoTenantSeeder` dans `DatabaseSeeder`.

| Table | Lignes | Détail |
| --- | --- | --- |
| `countries` | 6 | CI, BF, ML, NE, SN, TG |
| `currencies` | 3 | XOF (0 décimale), EUR, USD |
| `exchange_rates` | 1 | EUR → XOF = `655.95700000`, parité officielle BCEAO depuis 1999-01-01 |
| `timezones` | 7 | zones BCEAO + UTC, dont `Africa/Abidjan` |
| `units` | 6 | PC, KG, G, L, ML, H |
| `unit_conversions` | 4 | KG ↔ G, L ↔ ML |
| `tax_rates` | 2 | TVA Côte d’Ivoire : 18 % normal, 9 % réduit (DGI/CGI) |
| `plans` | 4 | définitions de `config/resto.plans` |

Les comptes démo restent conditionnés à `local`/`testing` et à `RESTO_DEMO_SEED=true` (la clé interne `resto.demo.enabled` en découle) ; aucune donnée fictive n’est prévue en production.

## 2.6 Vérifications

- `migrate:fresh` puis `migrate:rollback` complets : verts sur SQLite (fichier temporaire) et MySQL `resto_manager_test`. Le rollback de la 28e migration est vérifié séparément sur les deux moteurs.
- Comptage MySQL après la Phase 4 : **59 tables de socle + 17 tables d’extension = 76 tables métier** ; 78 après la Phase 5, et toujours 78 après la Phase 6 (voir §2.9 et §2.10).
- `PhaseTwoSchemaTest` : index historique mis à jour vers `stock_levels_scope_variant_unique` ; 8 tests sur les tables, `tenant_id`, index, FK composites, instantanés, idempotence du seeder et refus d’un stock négatif.
- Suite complète après Phase 6 : **111 tests / 1090 assertions** sur SQLite `:memory:` et **111 tests / 1093 assertions** sur MySQL 8.4.9. La suite Phase 6 dédiée est de **21 tests / 249 assertions** sur MySQL.
- Suite complète après la Phase 11 : **193 tests / 1941 assertions** sur MySQL 8.4.9, dont **15 tests / 139 assertions** dédiés aux notifications, à l’idempotence de synchronisation et au schéma Phase 11. `migrate:fresh --seed`, `migrate:rollback --step=1` puis `migrate` verts sur les **33 migrations**.
- `vendor\bin\pint --format agent`, `npm.cmd run typecheck` et `npm.cmd run build` : verts.

## 2.7 Volontairement hors périmètre schéma

- Modèles, services métier, transactions et verrous `lockForUpdate()` : phases 5 à 10 et 12.
- Écrans catalogue, stock, caisse, ventes et paramètres : phases 4 à 10.
- PWA/IndexedDB et rejeu offline : livrés et vérifiés en Phase 11 (aucune table supplémentaire).
- Adaptateurs Mobile Money et callbacks prestataire : Phase 9 (structure) puis intégration réelle sous réserve de credentials.
- Durcissement production, sauvegardes et charge : Phase 12.

## 2.8 Extension issue du cahier des charges à 12 phases

Deux migrations complémentaires ont été ajoutées sans réécrire le socle :

- `2026_11_26_180930_create_service_extension_tables.php` : 17 tables ;
- `2026_11_26_181003_add_service_extension_check_constraints.php` : 5 contraintes `CHECK`.

| Domaine | Tables ajoutées |
| --- | --- |
| Tables et service | `service_zones`, `dining_tables`, `table_groups`, `table_assignments`, `order_status_history` |
| Cuisine et bar | `preparation_stations`, `product_stations`, `station_tickets`, `station_ticket_items` |
| Documents et impression | `document_sequences`, `documents`, `document_status_history`, `printers`, `print_jobs` |
| Notifications | `notifications`, `notification_preferences` |
| Caisse | `payment_allocations` |

Règles associées :

- toutes les tables d’extension portent `tenant_id` et `UNIQUE (id, tenant_id)` ;
- les FK composites incluent `tenant_id`, y compris vers `order_items` qui reçoit son unicité `(id, tenant_id)` dans la migration ;
- `documents.source_type/source_id` reste volontairement polymorphique : la contrainte d’intégrité sera appliquée par le service de génération, pas par une FK impossible ;
- `station_tickets` permet un routing indépendant par poste (`kitchen`, `bar`, autre) tout en restant rattaché à la commande mère ;
- `document_sequences` garantit une numérotation unique par tenant/établissement/type/année ;
- les `CHECK` interdisent une capacité de table négative, une quantité d’article de ticket nulle ou négative, un montant d’allocation négatif, un numéro de séquence négatif et un nombre de tentatives d’impression négatif.

Le catalogue RBAC passe de 39 à **46 permissions** et de 5 à **9 rôles** : les 8 profils opérationnels demandés sont couverts, `accountant` restant disponible pour les finances. Aucun écran, service métier ou WebSocket n’a été ajouté avec ces tables : elles constituent le socle des phases 4 à 11.

## 2.9 Extension Phase 5 — catalogue et recettes

Une 27e migration, `2026_11_26_194408_add_phase_five_catalog_rules.php`, complète le schéma sans réécrire les tables existantes :

| Ajout | Détail |
| --- | --- |
| `recipe_snapshots` | Copie immuable du nom, rendement, devise, coût, date d’effet, ingrédients JSON et hash SHA-256 de la version publiée ; FK composites vers `recipe_versions` et `products`, FK vers `units`. |
| `product_availability_overrides` | Dérogation du gérant par produit/variante/établissement, fenêtre de validité et clé de portée déterministe. |
| `product_prices.price_scope_key` | Colonne nullable backfillée puis rendue unique avec `(tenant_id, product_id)` pour contourner l’unicité SQL des `NULL`. |
| `sale_items.recipe_snapshot_id` | FK composite `(recipe_snapshot_id, tenant_id)` vers l’instantané, en `restrictOnDelete()`. |
| 5 `CHECK` | Montants de prix non négatifs, version/rendement positifs, quantité d’ingrédient positive, rendement de snapshot positif, ordre de validité des dérogations. |

Le `down()` SQLite de cette migration reconstruit `sale_items` avec `dropForeign(['recipe_snapshot_id', 'tenant_id'])` : SQLite n’associe pas de nom aux contraintes ajoutées par `ALTER TABLE`, ce qui rendait `DROP CONSTRAINT` non portable. MySQL conserve un `DROP FOREIGN KEY` explicite.

Le total passe donc de 76 à **78 tables métier**. Aucun modèle Eloquent n’a été ajouté : les services Phase 5 utilisent `DB::table()` avec `tenant_id` filtré et `DB::transaction()` pour la publication des recettes.

## 2.10 Extension Phase 6 — règles de stock et de traçabilité

La 28e migration, `2026_11_26_212515_add_phase_six_stock_rules.php`, consolide les règles de stock sans créer de table :

| Ajout | Détail |
| --- | --- |
| `stock_levels.variant_key` | Backfillée par `COALESCE(CAST(variant_id AS CHAR), '')`, puis intégrée à l’unique `stock_levels_scope_variant_unique` `(tenant_id, establishment_id, product_id, unit_id, variant_key)`. |
| `stock_movements.idempotency_key` | Unique `(tenant_id, idempotency_key)` ; générée par hash du contexte et de la pièce justificative, elle rend le rejeu sans effet. |
| Coûts | `unit_cost_minor` sur les mouvements et les lots, `stock_lots.received_at` et `expiry_date` pour le FIFO ; le coût des réceptions fournisseur est propagé au lot. |
| Uniques `(id, tenant_id)` | 5 contraintes ajoutées pour rendre les FK composites vérifiables sur les tables de stock, inventaire, transfert et achat. |
| 14 `CHECK` | Mouvement non nul et documenté, coûts non négatifs, statuts valides, quantités de transfert/réception strictement positives et jamais supérieures à la quantité commandée/expédiée, prix unitaires non négatifs. |

Décisions verrouillées :

- mouvements signés : entrée positive, sortie négative, avec `CHECK (quantity <> 0)` ;
- pièce justificative obligatoire : `source_type`, `source_id` et `reference` non vides, validés dans `StockMovementService` **et** par `CHECK` ;
- lots FIFO triés par `received_at` puis `id`, valorisation FIFO avec repli sur `product_prices.cost_minor` ;
- aucune réécriture d’un prix ou d’une recette passée : les corrections sont des écritures compensatoires ;
- rollback prévu : suppression des colonnes, uniques et `CHECK` ajoutés, avec reconstruction portable des tables concernées sur SQLite.

Le total reste **78 tables métier** et passe à **28 migrations**. Aucun slug de permission n’est créé : le catalogue reste à **46 permissions / 9 rôles**.

## 2.11 Extension Phase 10 — personnel et rapports

- La 32e migration crée `attendance_corrections` : clé `(tenant_id, idempotency_key)`, FK composites `(attendance_id, tenant_id)`, `(employee_id, tenant_id)`, `(establishment_id, tenant_id)`, motif d’au moins 5 caractères et `delta_minutes = new_worked_minutes - previous_worked_minutes`. Aucune correction n’écrase la présence d’origine.
- index de contexte `(tenant_id, establishment_id, work_date)` sur `attendances`, `(tenant_id, establishment_id, status)` sur `employees`, `(tenant_id, type, created_at)` sur `documents` ; unicité `(id, tenant_id)` sur `attendances` ; 8 `CHECK` réversibles.
- Le type `documents` accepte `report`. Le total passe à **79 tables métier** sur **32 migrations**, sans nouveau slug de permission.

## 2.12 Extension Phase 11 — notifications et synchronisation ✅ validée techniquement

La 33e migration `2026_11_27_150000_add_phase_eleven_notification_sync_rules.php` n’ajoute aucune table : elle consolide les règles déjà servies par les services.

| Ajout | Détail |
| --- | --- |
| `notifications.dedupe_key` | Unique `(tenant_id, dedupe_key)`, clé suffixée `:{userId}` produite par `NotificationService::emit()` ; une préférence absente vaut activée. |
| Index de contexte | `(tenant_id, type, created_at)` sur `notifications`, `(tenant_id, type, enabled)` sur `notification_preferences`, `(tenant_id, entity_type, status)` sur `sync_events`, `(tenant_id, source, created_at)` sur `sales`. |
| `sales.source` / `sales.client_created_at` | `source` vaut `pos` ou `offline` ; la vente synchronisée reste `draft` avec `idempotency_key = UUID client`, sans stock consommé avant validation en caisse. |
| 5 `CHECK` | types de notifications et préférences limités à `order_ready`, `order_late`, `stock_low`, `stock_out`, `cash_close`, `sync_error` ; canal `in_app` uniquement ; statuts `sync_events` dans `pending`/`synced`/`conflict`/`failed` ; `sales.source` dans `pos`/`offline`. |

Décisions verrouillées :

- `UNIQUE (tenant_id, idempotency_key)` sur `sales` et `sync_events` rend le rejeu idempotent ; un UUID déjà lié à une autre clé reste un conflit, mais une même clé peut corriger un prix divergent après un `409` ;
- `PriceService` recalcule les montants côté serveur ; `unit_price_minor` du client ne sert qu’à détecter le conflit ;
- aucun stock n’est réservé ni consommé à la synchronisation : la vente reste `draft` jusqu’à la validation en caisse ;
- le `down()` retire les `CHECK`, index et colonnes ajoutés, avec `DROP CONSTRAINT` sur SQLite et `DROP CHECK` sur MySQL ; rollback vérifié puis réapplication réussie ;
- total après la Phase 11 : **79 tables métier**, **33 migrations**, **46 permissions / 9 rôles** inchangés. Aucune donnée fictive en production : le jeu démo reste conditionné à `local`/`testing` et `RESTO_DEMO_SEED=true`.

## 2.13 Extension Phase 12 — sécurité et MFA ✅ validée

La 34e migration `2026_11_27_160000_add_phase_twelve_security_rules.php` ajoute une table et trois colonnes ; elle est réversible sur SQLite et MySQL (vérifié par rollback puis réapplication). `mfa_recovery_codes` est rattachée à `users` (identité plateforme) et non à un tenant : l’accès reste filtré par l’utilisateur authentifié dans `MfaService`.

| Ajout | Détail |
| --- | --- |
| `users.mfa_secret` | Secret TOTP chiffré par `MfaService` avec la clé applicative ; colonne `hidden` dans le modèle, jamais exposée dans les props Inertia ni dans l’audit. |
| `users.mfa_enabled_at` / `mfa_last_used_at` | Horodatages castés en `datetime` ; `hasMfaEnabled()` dérive l’état depuis `mfa_enabled_at`. |
| `mfa_recovery_codes` | `id`, `user_id`, `code_hash`, `used_at`, horodatages. `UNIQUE (user_id, code_hash)` empêche tout doublon pour un même utilisateur ; FK `user_id → users.id` avec `cascadeOnDelete()` et index `(user_id, used_at)`. |

Décisions verrouillées :

- aucun nouveau slug de permission : la MFA est un contrôle d’authentification, pas une fonction délégable (`46 permissions / 9 rôles` inchangés depuis l’extension initiale du catalogue RBAC, testés) ;
- `RESTO_ENFORCE_MFA` est évalué dans tous les environnements (défaut `false`) et impose la MFA à `owner` / `is_platform_admin` une fois activé ; les comptes déjà inscrits restent challengés ;
- les jetons Sanctum n’ajoutent pas de table : `personal_access_tokens` existe depuis le socle, seule la configuration d’expiration change ; le marqueur interne `mfa-verified` est une portance ajoutée aux jetons créés ;
- les index et contraintes de concurrence sont applicatifs (`insertOrIgnore()` + `lockForUpdate()` dans `DocumentService`) et non portés par cette migration ;
- total final : **80 tables métier**, **34 migrations**, **46 permissions / 9 rôles**. `migrate:fresh --seed`, `migrate:rollback --step=1` puis `migrate` rejoués sur MySQL 8.4.9.
