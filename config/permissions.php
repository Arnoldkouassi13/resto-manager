<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Catalogue de permissions
|--------------------------------------------------------------------------
| Source unique de vérité. Les permissions sont globales (pas de tenant_id) ;
| leur attribution se fait par rôle, lui-même rattaché à une entreprise.
| Le préfixe correspond au module métier.
*/
return [
    'dashboard' => [
        'dashboard.view' => ['Voir le tableau de bord', 'Consulter les indicateurs de l’entreprise.'],
    ],
    'organisation' => [
        'establishments.view' => ['Voir les établissements', 'Consulter les points de vente de l’entreprise.'],
        'establishments.manage' => ['Gérer les établissements', 'Créer, modifier et désactiver les établissements.'],
        'users.view' => ['Voir les utilisateurs', 'Consulter les membres et leurs affectations.'],
        'users.manage' => ['Gérer les utilisateurs', 'Inviter, suspendre et affecter les membres.'],
        'roles.manage' => ['Gérer les rôles', 'Créer des rôles et attribuer des permissions.'],
        'settings.manage' => ['Gérer les paramètres', 'Modifier la devise, le fuseau horaire et les options.'],
    ],
    'catalogue' => [
        'catalog.view' => ['Voir le catalogue', 'Consulter produits, catégories et prix.'],
        'catalog.manage' => ['Gérer le catalogue', 'Créer et modifier produits, catégories et prix.'],
        'units.manage' => ['Gérer les unités', 'Configurer les unités et conversions.'],
    ],
    'stocks' => [
        'stocks.view' => ['Voir les stocks', 'Consulter les niveaux, lots et mouvements.'],
        'stocks.adjust' => ['Ajuster les stocks', 'Enregistrer des mouvements manuels justifiés.'],
        'inventories.manage' => ['Gérer les inventaires', 'Ouvrir, compter et valider un inventaire.'],
        'transfers.manage' => ['Gérer les transferts', 'Expédier et réceptionner des transferts.'],
        'suppliers.view' => ['Voir les fournisseurs', 'Consulter le répertoire fournisseurs.'],
        'suppliers.manage' => ['Gérer les fournisseurs', 'Créer et modifier les fournisseurs.'],
        'purchases.view' => ['Voir les achats', 'Consulter commandes et réceptions.'],
        'purchases.manage' => ['Gérer les achats', 'Créer commandes, réceptions et paiements fournisseurs.'],
    ],
    'production' => [
        'recipes.view' => ['Voir les recettes', 'Consulter les recettes et leurs coûts.'],
        'recipes.manage' => ['Gérer les recettes', 'Créer et versionner les recettes.'],
    ],
    'ventes' => [
        'orders.view' => ['Voir les commandes', 'Consulter les commandes et leur avancement.'],
        'orders.manage' => ['Gérer les commandes', 'Créer, modifier et annuler des commandes.'],
        'kitchen.manage' => ['Gérer la cuisine', 'Préparer et marquer les plats servis.'],
        'sales.create' => ['Encaisser une vente', 'Ouvrir une vente et enregistrer les paiements.'],
        'sales.view' => ['Voir les ventes', 'Consulter l’historique des ventes.'],
        'sales.refund' => ['Rembourser une vente', 'Créer un remboursement compensatoire.'],
        'cash.open' => ['Ouvrir une caisse', 'Démarrer une session de caisse.'],
        'cash.close' => ['Clôturer une caisse', 'Compter et clôturer une session de caisse.'],
        'cash.view' => ['Voir la caisse', 'Consulter les sessions et mouvements de caisse.'],
    ],
    'service' => [
        'tables.view' => ['Voir les tables', 'Consulter le plan et le statut des tables.'],
        'tables.manage' => ['Gérer les tables', 'Créer des zones, déplacer et regrouper les tables.'],
        'bar.manage' => ['Gérer le bar', 'Préparer et marquer les boissons servies.'],
        'documents.view' => ['Voir les documents', 'Consulter les bons et tickets générés.'],
        'documents.print' => ['Imprimer les documents', 'Émettre les bons et tickets sur imprimante ou PDF.'],
        'notifications.view' => ['Voir les notifications', 'Consulter les alertes opérationnelles.'],
        'printers.manage' => ['Gérer les imprimantes', 'Configurer les imprimantes par poste de travail.'],
    ],
    'finances' => [
        'expenses.manage' => ['Gérer les dépenses', 'Enregistrer et catégoriser les dépenses.'],
        'treasury.view' => ['Voir la trésorerie', 'Consulter les comptes et flux de trésorerie.'],
        'reports.view' => ['Voir les rapports', 'Consulter les rapports financiers et opérationnels.'],
    ],
    'personnel' => [
        'employees.view' => ['Voir le personnel', 'Consulter les employés et contrats.'],
        'employees.manage' => ['Gérer le personnel', 'Créer et modifier les dossiers employés.'],
        'attendance.manage' => ['Gérer les présences', 'Enregistrer et corriger les présences.'],
    ],
    'abonnement' => [
        'subscription.view' => ['Voir l’abonnement', 'Consulter le plan, les factures et les limites.'],
        'subscription.manage' => ['Gérer l’abonnement', 'Changer de plan et régler les factures SaaS.'],
    ],
    'systeme' => [
        'audit.view' => ['Voir l’audit', 'Consulter le journal des opérations sensibles.'],
        'sync.manage' => ['Gérer la synchronisation', 'Superviser les appareils et opérations hors ligne.'],
    ],
];
