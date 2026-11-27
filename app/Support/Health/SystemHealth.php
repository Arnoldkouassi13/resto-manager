<?php

declare(strict_types=1);

namespace App\Support\Health;

use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class SystemHealth
{
    /**
     * @return array{
     *     status: string,
     *     checks: array<int, array{key: string, label: string, status: string, value: string, hint: string}>,
     *     versions: array<string, string>,
     *     generated_at: string
     * }
     */
    public function snapshot(): array
    {
        $checks = [
            $this->databaseCheck(),
            $this->cacheCheck(),
            $this->queueCheck(),
            $this->storageCheck(),
            $this->configCheck(),
            $this->timezoneCheck(),
        ];

        $status = 'ok';

        foreach ($checks as $check) {
            if ($check['status'] === 'error') {
                $status = 'error';
                break;
            }

            if ($check['status'] === 'warning' && $status === 'ok') {
                $status = 'warning';
            }
        }

        return [
            'status' => $status,
            'checks' => $checks,
            'versions' => $this->versions(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array{key: string, label: string, status: string, value: string, hint: string}
     */
    private function databaseCheck(): array
    {
        try {
            $connection = DB::connection();
            $connection->getPdo();

            $driver = $connection->getDriverName();
            $version = match ($driver) {
                'mysql', 'mariadb' => (string) $connection->selectOne('select version() as version')?->version,
                'sqlite' => (string) $connection->selectOne('select sqlite_version() as version')?->version,
                'pgsql' => (string) $connection->selectOne('show server_version')?->server_version,
                default => 'inconnue',
            };

            return $this->check('database', 'Base de données', 'ok', "{$driver} {$version}", 'Connexion SQL opérationnelle.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->check('database', 'Base de données', 'error', 'indisponible', 'Vérifiez DB_* et le serveur MySQL.');
        }
    }

    /**
     * @return array{key: string, label: string, status: string, value: string, hint: string}
     */
    private function cacheCheck(): array
    {
        $key = 'resto:health:'.Str::random(12);

        try {
            Cache::put($key, 'ok', 10);
            $value = Cache::get($key);
            Cache::forget($key);

            return $value === 'ok'
                ? $this->check('cache', 'Cache', 'ok', (string) config('cache.default'), 'Lecture et écriture vérifiées.')
                : $this->check('cache', 'Cache', 'error', (string) config('cache.default'), 'La valeur écrite n’a pas été relue.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->check('cache', 'Cache', 'error', (string) config('cache.default'), 'Vérifiez le driver de cache.');
        }
    }

    /**
     * @return array{key: string, label: string, status: string, value: string, hint: string}
     */
    private function queueCheck(): array
    {
        $driver = (string) config('queue.default');

        try {
            $pending = match ($driver) {
                'database' => DB::table('jobs')->count(),
                'redis' => (int) Redis::connection()->llen('queues:default'),
                default => 0,
            };

            $status = $driver === 'sync' ? 'warning' : 'ok';
            $hint = $driver === 'sync'
                ? 'Le driver sync exécute les jobs dans la requête. Utilisez Redis ou database en production.'
                : 'File de traitement accessible.';

            return $this->check('queue', 'File d’attente', $status, "{$driver} · {$pending} en attente", $hint);
        } catch (Throwable $exception) {
            report($exception);

            return $this->check('queue', 'File d’attente', 'error', $driver, 'Impossible de lire la file d’attente.');
        }
    }

    /**
     * @return array{key: string, label: string, status: string, value: string, hint: string}
     */
    private function storageCheck(): array
    {
        $path = 'healthcheck/'.Str::random(16).'.txt';

        try {
            Storage::disk('local')->put($path, 'ok');
            $value = Storage::disk('local')->get($path);
            Storage::disk('local')->delete($path);

            return $value === 'ok'
                ? $this->check('storage', 'Stockage', 'ok', (string) config('filesystems.default'), 'Écriture et suppression vérifiées.')
                : $this->check('storage', 'Stockage', 'error', (string) config('filesystems.default'), 'La lecture du fichier de test a échoué.');
        } catch (Throwable $exception) {
            report($exception);

            return $this->check('storage', 'Stockage', 'error', (string) config('filesystems.default'), 'Vérifiez les droits sur storage/.');
        }
    }

    /**
     * @return array{key: string, label: string, status: string, value: string, hint: string}
     */
    private function configCheck(): array
    {
        $missing = [];

        if (blank(config('app.key'))) {
            $missing[] = 'APP_KEY';
        }

        if (blank(config('app.url'))) {
            $missing[] = 'APP_URL';
        }

        if ($missing !== []) {
            return $this->check('config', 'Configuration', 'error', implode(', ', $missing), 'Complétez le fichier .env.');
        }

        $debug = (bool) config('app.debug');
        $production = app()->isProduction();

        if ($production && $debug) {
            return $this->check('config', 'Configuration', 'error', 'APP_DEBUG=true', 'Désactivez le debug en production.');
        }

        return $this->check(
            'config',
            'Configuration',
            $debug ? 'warning' : 'ok',
            $debug ? 'debug local' : 'mode production',
            $debug ? 'Le mode debug expose des détails techniques.' : 'Configuration de base valide.',
        );
    }

    /**
     * @return array{key: string, label: string, status: string, value: string, hint: string}
     */
    private function timezoneCheck(): array
    {
        $timezone = (string) config('resto.timezone');

        try {
            new DateTimeZone($timezone);

            return $this->check('timezone', 'Fuseau horaire', 'ok', $timezone, 'Fuseau IANA valide.');
        } catch (Throwable) {
            return $this->check('timezone', 'Fuseau horaire', 'error', $timezone, 'Fuseau IANA invalide.');
        }
    }

    /**
     * @return array<string, string>
     */
    private function versions(): array
    {
        return [
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'environment' => app()->environment(),
            'timezone' => (string) config('resto.timezone'),
            'currency' => (string) config('resto.currency.code'),
            'database_driver' => (string) config('database.default'),
            'cache_driver' => (string) config('cache.default'),
            'queue_driver' => (string) config('queue.default'),
            'session_driver' => (string) config('session.driver'),
        ];
    }

    /**
     * @return array{key: string, label: string, status: string, value: string, hint: string}
     */
    private function check(string $key, string $label, string $status, string $value, string $hint): array
    {
        return compact('key', 'label', 'status', 'value', 'hint');
    }
}
