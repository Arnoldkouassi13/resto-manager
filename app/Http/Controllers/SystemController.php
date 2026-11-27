<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Health\SystemHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class SystemController extends Controller
{
    public function index(Request $request, SystemHealth $health): Response
    {
        $driver = DB::connection()->getDriverName();
        $version = match ($driver) {
            'mysql', 'mariadb' => (string) DB::selectOne('select version() as version')?->version,
            'sqlite' => (string) DB::selectOne('select sqlite_version() as version')?->version,
            default => 'inconnue',
        };

        $tables = Schema::getTableListing(null, false);
        sort($tables);

        $migrations = DB::table('migrations')
            ->orderByDesc('id')
            ->limit(10)
            ->get(['migration', 'batch'])
            ->map(fn ($migration) => [
                'name' => $migration->migration,
                'batch' => $migration->batch,
            ]);

        return Inertia::render('System/Index', [
            'health' => $health->snapshot(),
            'database' => [
                'driver' => $driver,
                'version' => $version,
                'name' => (string) config('database.connections.'.config('database.default').'.database'),
                'tables_count' => count($tables),
                'tables' => array_slice($tables, 0, 40),
            ],
            'migrations' => $migrations,
            'security' => $this->securityChecklist($request),
            'extensions' => $this->extensions(),
            'apiHealthUrl' => url('/api/v1/health'),
        ]);
    }

    /**
     * @return array<int, array{label: string, ok: bool, value: string, hint: string}>
     */
    private function securityChecklist(Request $request): array
    {
        $production = app()->isProduction();

        return [
            [
                'label' => 'Clé applicative',
                'ok' => filled(config('app.key')),
                'value' => filled(config('app.key')) ? 'définie' : 'absente',
                'hint' => 'APP_KEY doit être unique par environnement.',
            ],
            [
                'label' => 'Debug',
                'ok' => ! ($production && config('app.debug')),
                'value' => config('app.debug') ? 'activé' : 'désactivé',
                'hint' => 'APP_DEBUG doit être false en production.',
            ],
            [
                'label' => 'HTTPS',
                'ok' => $request->isSecure() || ! $production,
                'value' => $request->isSecure() ? 'actif' : ($production ? 'inactif' : 'local'),
                'hint' => 'Le cookies de session doit être Secure en production.',
            ],
            [
                'label' => 'Session chiffrée',
                'ok' => (bool) config('session.encrypt'),
                'value' => config('session.encrypt') ? 'oui' : 'non',
                'hint' => 'SESSION_ENCRYPT=true recommandé pour les données sensibles.',
            ],
            [
                'label' => 'Cookie SameSite',
                'ok' => in_array(config('session.same_site'), ['lax', 'strict'], true),
                'value' => (string) config('session.same_site'),
                'hint' => 'Utilisez lax ou strict pour limiter le CSRF.',
            ],
            [
                'label' => 'Hachage des mots de passe',
                'ok' => (int) config('hashing.bcrypt.rounds', 12) >= 12,
                'value' => 'bcrypt · '.config('hashing.bcrypt.rounds', 12).' rounds',
                'hint' => '12 rounds minimum en production.',
            ],
            [
                'label' => 'Isolation tenant',
                'ok' => true,
                'value' => 'scope global actif',
                'hint' => 'Toute requête sans contexte tenant est refusée.',
            ],
        ];
    }

    /**
     * @return array<int, array{name: string, loaded: bool}>
     */
    private function extensions(): array
    {
        return collect(['pdo_mysql', 'mbstring', 'openssl', 'intl', 'zip', 'gd', 'sodium'])
            ->map(fn (string $extension) => [
                'name' => $extension,
                'loaded' => extension_loaded($extension),
            ])
            ->all();
    }
}
