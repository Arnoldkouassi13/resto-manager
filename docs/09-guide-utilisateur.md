# 9. Guide utilisateur

Ce guide décrit les opérations quotidiennes dans RESTO MANAGER. Les écrans affichés dépendent des permissions attribuées à votre rôle dans votre établissement : un caissier ne voit pas l’administration, un serveur ne voit pas les achats.

## 9.1 Connexion, inscription et sécurité du compte

1. Ouvrez l’adresse de l’application, puis saisissez votre e-mail et votre mot de passe. Si vous n’avez pas encore de compte, cliquez sur **S’inscrire** : indiquez votre nom complet, le nom de votre entreprise, votre e-mail et un mot de passe d’au moins 8 caractères confirmé. La validation crée immédiatement votre entreprise, son établissement principal et votre compte propriétaire, puis vous ouvre le tableau de bord (ou la configuration MFA si elle est imposée). Trois tentatives d’inscription par minute sont autorisées par e-mail et par adresse IP.
2. Si votre rôle l’exige, vous êtes conduit vers `/mfa/setup` lors de la première connexion, puis vers `/mfa/challenge` à chaque nouvelle session.
3. Sur `/mfa/setup`, ajoutez le secret affiché dans une application TOTP (Google Authenticator, Authy, 1Password…), saisissez le code à six chiffres **et votre mot de passe**, puis validez.
4. Conservez immédiatement les **codes de récupération** affichés une seule fois : chacun permet une connexion si votre téléphone est indisponible. Rangez-les dans un gestionnaire de mots de passe ou hors ligne, jamais dans un e-mail.
5. Sur `/mfa/challenge`, saisissez le code TOTP courant ou un code de récupération inutilisé. Le menu latéral « Sécurité MFA » permet de régénérer les codes avec un **TOTP actuel et votre mot de passe**, ou de désactiver la protection avec votre mot de passe.

Cinq essais infructueux par minute sont tolérés sur le challenge MFA. Au-delà, attendez la fin de la fenêtre.

## 9.2 Organisation de l’écran

- Le bandeau supérieur affiche l’entreprise et l’établissement actifs ; les switchers permettent d’en changer si vous y avez accès. Le contexte est toujours vérifié côté serveur.
- La navigation est regroupée en **Pilotage** (tableau de bord, rapports, notifications, sécurité), **Service** (tables, commandes, cuisine, bar, caisse, ventes, documents, mode hors ligne), **Exploitation** (catalogue, recettes, stocks, inventaires, transferts, fournisseurs, achats), **Organisation** (établissements, équipe & rôles, employés, pointage, paramètres) et **Système** (diagnostic).
- Les icônes et libellés masqués correspondent à des permissions : leur absence est normale.
- Aucune page n’est mise en cache hors ligne : seul le catalogue et la file de ventes sont conservés localement dans le navigateur.

## 9.3 Service en salle

1. `/tables` : sélectionnez une table libre ou occupée, consultez sa zone et son état.
2. `/orders` : créez une commande, ajoutez des articles, affectez un serveur, puis envoyez-la en cuisine. Le statut `sent` alimente automatiquement les écrans cuisine/bar.
3. `/kitchen` et `/bar` : les bons apparaissent en quelques secondes via un polling de 5 s. Faites passer `new` → `preparing` → `ready` → `handed`. Une commande prête devient visible par le serveur sans créer de vente.
4. Une commande annulée libère immédiatement le stock réservé ; une commande servie ne consomme pas le stock : la consommation a lieu à la validation de la vente.

## 9.4 Caisse et ventes

1. `/cash` : ouvrez une session avec le solde réel du tiroir. Une seule session peut être ouverte par établissement. Le solde théorique n’intègre que les paiements **espèces confirmés**.
2. Les paiements `card` et `mobile_money` restent `pending` tant qu’aucun prestataire réel n’a confirmé la transaction : ils n’alimentent pas le tiroir et ne comptent pas dans l’encaissement confirmé.
3. `/sales` : validez la vente. La validation consomme le stock réservé, génère le numéro `VTE-…` et rend la vente immuable. Une vente validée ne peut plus être modifiée ni supprimée.
4. Un remboursement crée une écriture compensatoire `RMB-…` sans réécrire la vente d’origine, et ne peut pas dépasser le montant payé.
5. Clôturez la session avec le montant compté : l’écart est calculé et journalisé. Une alerte signale une session ouverte depuis plus de 12 h.
6. `/documents` permet de consulter et réimprimer reçus, remboursements, rapports et sessions ; le PDF est généré sans dépendance externe. Le bouton d’impression file un job `queued` tant qu’aucune imprimante n’est pilotée.

## 9.5 Stocks, achats et recettes

- `/stocks` : consultez les niveaux par établissement, ajustez une quantité avec une pièce justificative, recevez les alertes de stock faible (seuil 5 unités) et de rupture.
- `/transfers` : expédiez puis recevez un transfert entre établissements ; le stock n’est jamais négatif.
- `/suppliers` et `/purchases` : créez un fournisseur, un bon de commande `CMD-…`, puis la réception `RCV-…` qui alimente le stock.
- `/recipes` : une recette versionnée sert de référence ; les ventes conservent un instantané, donc modifier une recette ne réécrit pas l’historique.

## 9.6 Notifications et travail hors ligne

- `/notifications` : les alertes `order_ready`, `order_late`, `stock_low`, `stock_out`, `cash_close` et `sync_error` apparaissent une seule fois par utilisateur. `/notifications/preferences` permet de désactiver un type en `in_app`. La liste est actualisée toutes les 5 s sans WebSocket.
- `/offline` : en cas de perte réseau, le catalogue disponible localement permet de préparer une vente. Le brouillon reçoit un UUID client ; sa synchronisation via `POST /api/v1/sync/sales` crée une vente `draft` avec `source = offline`, **sans consommer de stock ni la valider**.
- Le serveur recalcule tous les prix. Si le prix client diffère, la synchronisation renvoie `409` et l’écran affiche « Conflit détecté — client : 1 / serveur : 800 ». Corrigez le brouillon et renvoyez-le avec la même clé, ou supprimez-le.
- Un double envoi du même brouillon ne crée qu’une seule vente : le rejeu répond `200` avec `replayed: true`.

## 9.7 Administration

- `/team` : rôles et permissions par établissement (46 permissions figées, 9 rôles). Toute modification est auditée.
- `/employees` et `/attendance` : dossiers, contrats, présence et corrections ; les écarts restent traçables.
- `/reports` : les chiffres sont calculés à partir de pièces immuables ; le total confirmé exclut les paiements en attente et les remboursements sont comptés séparément.
- `/settings` : paramètres d’entreprise, zones, postes de préparation et imprimantes.
- `/system` : diagnostic réservé à `audit.view` (versions, migrations, configuration).

## 9.8 Bonnes pratiques

- Ne partagez jamais votre compte ni votre token API. Révoquez un jeton depuis `DELETE /api/v1/tokens/{id}` dès qu’un appareil est perdu : cette opération n’est possible que depuis une session web vérifiée, pas avec le jeton lui-même.
- Utilisez toujours la caisse ouverte de l’établissement courant ; changer d’établissement pendant une vente change le contexte côté serveur.
- En cas de doute sur un stock, consultez les mouvements plutôt que de corriger directement la quantité.
- Si une page affiche une erreur `403 mfa_required` ou `Aucune entreprise active`, reconnectez-vous et vérifiez le challenge MFA et le switcher d’établissement.
- Signalez tout comportement inattendu au responsable : le journal d’audit permet de reconstituer l’opération sans modifier les données.
