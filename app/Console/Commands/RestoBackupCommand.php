<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\BackupCrypto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class RestoBackupCommand extends Command
{
    /** @var string */
    protected $signature = 'resto:backup {--name= : Préfixe lisible du fichier de sauvegarde}';

    /** @var string */
    protected $description = 'Exporte MySQL puis chiffre la sauvegarde avec OpenSSL et une phrase secrète';

    public function handle(BackupCrypto $crypto): int
    {
        $connectionName = (string) config('database.default');
        /** @var array<string, mixed> $connection */
        $connection = config("database.connections.{$connectionName}", []);

        if (($connection['driver'] ?? null) !== 'mysql') {
            $this->error('La sauvegarde chiffrée est implémentée pour MySQL uniquement.');

            return self::FAILURE;
        }

        $passphrase = (string) config('resto.backup.passphrase', '');

        if ($passphrase === '') {
            $this->error('BACKUP_PASSPHRASE doit être définie avant toute sauvegarde.');

            return self::FAILURE;
        }

        $mysqldump = (string) config('resto.backup.mysqldump', 'mysqldump');
        $database = (string) $connection['database'];

        $result = Process::timeout(600)
            ->env([
                'MYSQL_PWD' => (string) $connection['password'],
            ])
            ->run([
                $mysqldump,
                '--host='.(string) $connection['host'],
                '--port='.(string) $connection['port'],
                '--user='.(string) $connection['username'],
                '--single-transaction',
                '--quick',
                '--skip-lock-tables',
                '--no-tablespaces',
                '--routines',
                '--triggers',
                '--hex-blob',
                '--add-drop-table',
                $database,
            ]);

        if (! $result->successful() || trim($result->output()) === '') {
            $this->error('mysqldump a échoué : '.trim($result->errorOutput()));

            return self::FAILURE;
        }

        $sql = $result->output();
        $tableCount = preg_match_all('/^CREATE TABLE /mi', $sql);
        $sql .= "\n-- resto-table-counts:v1 ".json_encode($this->tableCounts(), JSON_THROW_ON_ERROR)."\n";

        $directory = storage_path((string) config('resto.backup.directory', 'app/backups'));
        File::ensureDirectoryExists($directory, 0700);

        $label = $this->option('name');
        $normalized = is_string($label) && $label !== ''
            ? preg_replace('/[^A-Za-z0-9_-]+/', '-', $label)
            : 'auto';
        $filename = date('Ymd-His').'-'.$normalized.'.sql.enc';
        $path = $directory.DIRECTORY_SEPARATOR.$filename;

        try {
            $envelope = $crypto->encrypt($sql, $passphrase);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        File::put($path, $envelope);
        File::chmod($path, 0600);
        $this->pruneOldBackups($directory);

        $this->info('Sauvegarde chiffrée : '.$path);
        $this->line('Tables exportées : '.$tableCount.' · Taille SQL : '.strlen($sql).' octets');
        $this->line('SHA-256 du plaintext : '.hash('sha256', $sql));

        return self::SUCCESS;
    }

    /**
     * @return array<string, int>
     */
    private function tableCounts(): array
    {
        $counts = [];

        foreach (DB::select('SHOW TABLES') as $row) {
            $values = array_values((array) $row);
            $table = (string) ($values[0] ?? '');

            if ($table !== '') {
                $counts[$table] = (int) DB::table($table)->count();
            }
        }

        ksort($counts);

        return $counts;
    }

    private function pruneOldBackups(string $directory): void
    {
        $retainDays = max(1, (int) config('resto.backup.retain_days', 14));
        $cutoff = now()->subDays($retainDays)->getTimestamp();

        foreach (File::files($directory) as $file) {
            if (! str_ends_with($file->getFilename(), '.sql.enc')) {
                continue;
            }

            if ($file->getMTime() < $cutoff) {
                File::delete($file->getPathname());
                $this->line('Sauvegarde expirée supprimée : '.$file->getFilename());
            }
        }
    }
}
