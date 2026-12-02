<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Identité produit
    |--------------------------------------------------------------------------
    | L'identité commerciale définitive sera choisie ultérieurement. Ces valeurs
    | sont centralisées pour permettre un rebranding sans toucher au métier.
    */
    'name' => env('RESTO_PRODUCT_NAME', 'Resto Manager'),
    'version' => env('RESTO_VERSION', '0.1.0'),
    'edition' => 'V1',

    /*
    |--------------------------------------------------------------------------
    | Devise et localisation
    |--------------------------------------------------------------------------
    | Les montants sont stockés en DECIMAL(15,2). L'exposant de la devise sert
    | à l'affichage (XOF = 0 décimale) et aux arrondis métier.
    */
    'currency' => [
        'code' => env('RESTO_CURRENCY', 'XOF'),
        'exponent' => (int) env('RESTO_CURRENCY_EXPONENT', 0),
        'symbol' => env('RESTO_CURRENCY_SYMBOL', 'FCFA'),
    ],
    'timezone' => env('RESTO_TIMEZONE', 'Africa/Abidjan'),
    'locale' => env('RESTO_LOCALE', 'fr'),
    'supported_locales' => ['fr', 'en'],

    /*
    |--------------------------------------------------------------------------
    | Abonnements
    |--------------------------------------------------------------------------
    | Les limites sont appliquées côté serveur. -1 signifie illimité.
    */
    'plans' => [
        'starter' => [
            'label' => 'Starter',
            'max_establishments' => 1,
            'max_users' => 5,
            'offline_sales' => false,
        ],
        'pro' => [
            'label' => 'Pro',
            'max_establishments' => 3,
            'max_users' => 20,
            'offline_sales' => true,
        ],
        'business' => [
            'label' => 'Business',
            'max_establishments' => 10,
            'max_users' => 75,
            'offline_sales' => true,
        ],
        'enterprise' => [
            'label' => 'Enterprise',
            'max_establishments' => -1,
            'max_users' => -1,
            'offline_sales' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Mode hors connexion (Phase 11)
    |--------------------------------------------------------------------------
    */
    'offline' => [
        'sale_ttl_hours' => (int) env('RESTO_OFFLINE_SALE_TTL', 72),
        'max_clock_drift_seconds' => 300,
        'catalog_cache_minutes' => 240,
    ],

    /*
    |--------------------------------------------------------------------------
    | Seuils des alertes opérationnelles (Phase 11)
    |--------------------------------------------------------------------------
    */
    'alerts' => [
        'late_order_minutes' => (int) env('RESTO_ALERT_LATE_ORDER_MINUTES', 20),
        'low_stock_threshold' => (float) env('RESTO_ALERT_LOW_STOCK_THRESHOLD', 5),
        'cash_close_after_hours' => (int) env('RESTO_ALERT_CASH_CLOSE_HOURS', 12),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sécurité
    |--------------------------------------------------------------------------
    */
    'security' => [
        'login_max_attempts' => (int) env('RESTO_LOGIN_MAX_ATTEMPTS', 5),
        'login_decay_seconds' => (int) env('RESTO_LOGIN_DECAY', 60),
        'register_max_attempts' => (int) env('RESTO_REGISTER_MAX_ATTEMPTS', 3),
        'register_decay_seconds' => (int) env('RESTO_REGISTER_DECAY', 60),
        'session_idle_minutes' => (int) env('RESTO_SESSION_IDLE', 120),
        'enforce_mfa' => (bool) env('RESTO_ENFORCE_MFA', false),
        'require_mfa_for_roles' => ['owner'],
        'api_max_attempts' => (int) env('RESTO_API_MAX_ATTEMPTS', 120),
        'api_decay_seconds' => (int) env('RESTO_API_DECAY', 60),
        'sync_max_attempts' => (int) env('RESTO_SYNC_MAX_ATTEMPTS', 30),
        'sync_decay_seconds' => (int) env('RESTO_SYNC_DECAY', 60),
        'mfa_max_attempts' => (int) env('RESTO_MFA_MAX_ATTEMPTS', 5),
        'mfa_decay_seconds' => (int) env('RESTO_MFA_DECAY', 60),
        'mfa_step_seconds' => 30,
        'mfa_window' => 1,
        'mfa_issuer' => env('RESTO_MFA_ISSUER', 'Resto Manager'),
        'mfa_recovery_codes' => 8,
        'token_expiration_days' => (int) env('RESTO_TOKEN_EXPIRATION_DAYS', 30),
        'trusted_proxies' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRUSTED_PROXIES', '')),
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sauvegardes chiffrées
    |--------------------------------------------------------------------------
    */
    'backup' => [
        'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
        'mysql' => env('BACKUP_MYSQL', 'mysql'),
        'directory' => env('BACKUP_DIRECTORY', 'app/backups'),
        'passphrase' => env('BACKUP_PASSPHRASE'),
        'retain_days' => (int) env('BACKUP_RETAIN_DAYS', 14),
    ],

    /*
    |--------------------------------------------------------------------------
    | Commande client publique
    |--------------------------------------------------------------------------
    | QR de table, borne tactile et commande à emporter. Le paiement en ligne
    | reste inactif tant qu’aucun prestataire n’est configuré.
    */
    'public_ordering' => [
        'rate_limit_per_minute' => (int) env('RESTO_PUBLIC_ORDER_RATE_LIMIT', 20),
        'online_payment_ready' => (bool) env('RESTO_ONLINE_PAYMENT_READY', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Démonstration locale uniquement
    |--------------------------------------------------------------------------
    */
    'demo' => [
        'enabled' => (bool) env('RESTO_DEMO_SEED', false),
        'password' => env('DEMO_PASSWORD'),
    ],
];
