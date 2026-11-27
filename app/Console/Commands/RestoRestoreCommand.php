<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\BackupCrypto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use JsonException;
use RuntimeException;

class RestoRestoreCommand extends Command
{
    /** @var string */
    protected $signature = 'resto:restore
                            {file : Fichier chiffré, relatif au répertoire de sauvegarde ou absolu}
                            {--force : Confirme la destruction de la base courante}';

    /** @var string */
    protected $description = 'Restaure réellement une sauvegarde chiffrée puis vérifie son contenu';

    public function handle(BackupCrypto $crypto): int
    {
        if (! (bool) $this->option('force')) {
            $this->error('La restauration détruit la base courante : ajoutez --force après avoir créé une sauvegarde de sécurité.');

            return self::FAILURE;
        }

        $connectionName = (string) config('database.default');
        /** @var array<string, mixed> $connection */
        $connection = config("database.connections.{$connectionName}", []);

        if (($connection['driver'] ?? null) !== 'mysql') {
            $this->error('La restauration chiffrée est implémentée pour MySQL uniquement.');

            return self::FAILURE;
        }

        $passphrase = (string) config('resto.backup.passphrase', '');

        if ($passphrase === '') {
            $this->error('BACKUP_PASSPHRASE doit être définie avant toute restauration.');

            return self::FAILURE;
        }

        $directory = realpath(storage_path((string) config('resto.backup.directory', 'app/backups')));

        if ($directory === false) {
            $this->error('Aucun répertoire de sauvegarde disponible.');

            return self::FAILURE;
        }

        $path = $this->resolvePath((string) $this->argument('file'), $directory);

        if ($path === null || ! File::exists($path)) {
            $this->error('Fichier de sauvegarde introuvable.');

            return self::FAILURE;
        }

        try {
            $sql = $crypto->decrypt((string) File::get($path), $passphrase);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $expectedTables = preg_match_all('/^CREATE TABLE /mi', $sql);
        $expectedCounts = $this->tableCounts($sql);

        if ($expectedTables === 0) {
            $this->error('La sauvegarde ne contient aucune table.');

            return self::FAILURE;
        }

        $this->line('Sauvegarde de sécurité de la base courante…');
        $safety = $this->call('resto:backup', ['--name' => 'pre-restore-'.date('Ymd-His')]);

        if ($safety !== self::SUCCESS) {
            $this->error('Sauvegarde de sécurité impossible : restauration annulée.');

            return self::FAILURE;
        }

        try {
            $this->dropAllTables($connectionName);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $mysql = (string) config('resto.backup.mysql', 'mysql');
        $result = Process::timeout(600)
            ->env(['MYSQL_PWD' => (string) $connection['password']])
            ->input("SET FOREIGN_KEY_CHECKS=0;\n{$sql}\nSET FOREIGN_KEY_CHECKS=1;\n")
            ->run([
                $mysql,
                '--host='.(string) $connection['host'],
                '--port='.(string) $connection['port'],
                '--user='.(string) $connection['username'],
                '--database='.(string) $connection['database'],
                '--default-character-set=utf8mb4',
            ]);

        if (! $result->successful()) {
            $this->error('mysql a échoué : '.trim($result->errorOutput()).' '.trim($result->output()));
            $this->warn('La sauvegarde de sécurité créée avant restauration reste disponible.');

            return self::FAILURE;
        }

        DB::purge($connectionName);
        DB::reconnect($connectionName);

        try {
            $actualTables = count(DB::select('SHOW TABLES'));
            $migrations = Schema::hasTable('migrations') ? DB::table('migrations')->count() : 0;
            $users = Schema::hasTable('users') ? DB::table('users')->count() : 0;
        } catch (\Throwable $exception) {
            $this->error('Vérification impossible : '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($actualTables !== $expectedTables || $migrations === 0 || $users === 0) {
            $this->error(sprintf(
                'Restauration incomplète : tables %d/%d, migrations %d, utilisateurs %d.',
                $actualTables,
                $expectedTables,
                $migrations,
                $users,
            ));

            return self::FAILURE;
        }

        if ($expectedCounts === null) {
            $this->warn('Sauvegarde sans empreinte de lignes : vérification partielle (tables, migrations, utilisateurs).');
        } else {
            foreach ($expectedCounts as $table => $expected) {
                $actual = Schema::hasTable($table) ? (int) DB::table($table)->count() : 0;

                if ($actual !== $expected) {
                    $this->error(sprintf(
                        'Restauration incomplète : table %s, lignes %d/%d.',
                        $table,
                        $actual,
                        $expected,
                    ));

                    return self::FAILURE;
                }
            }
        }

        $this->info(sprintf(
            'Restauration vérifiée : %d tables, %d migrations, %d utilisateurs.',
            $actualTables,
            $migrations,
            $users,
        ));

        return self::SUCCESS;
    }

    /**
     * @return array<string, int>|null
     */
    private function tableCounts(string $sql): ?array
    {
        if (preg_match('/^-- resto-table-counts:v1 (.+)$/m', $sql, $matches) !== 1) {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($matches[1], true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $counts = [];

        foreach ($decoded as $table => $count) {
            if (is_string($table) && is_int($count) && $count >= 0) {
                $counts[$table] = $count;
            }
        }

        return $counts === [] ? null : $counts;
    }

    private function resolvePath(string $file, string $directory): ?string
    {
        $absolute = str_starts_with($file, DIRECTORY_SEPARATOR)
            || str_starts_with($file, '/')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $file) === 1;

        $candidate = $absolute ? $file : $directory.DIRECTORY_SEPARATOR.$file;
        $real = realpath($candidate);
        $prefix = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if ($real === false || ! str_starts_with($real, $prefix)) {
            return null;
        }

        return $real;
    }

    private function dropAllTables(string $connectionName): void
    {
        $connection = DB::connection($connectionName);

        try {
            $connection->statement('SET FOREIGN_KEY_CHECKS=0');

            foreach ($connection->select('SHOW TABLES') as $row) {
                $values = array_values((array) $row);
                $table = (string) ($values[0] ?? '');

                if ($table === '') {
                    continue;
                }

                $connection->statement('DROP TABLE IF EXISTS `'.str_replace('`', '``', $table).'`');
            }
        } catch (\Throwable $exception) {
            throw new RuntimeException('Impossible de vider la base avant restauration : '.$exception->getMessage(), 0, $exception);
        } finally {
            $connection->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
