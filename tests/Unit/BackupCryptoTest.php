<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\BackupCrypto;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BackupCryptoTest extends TestCase
{
    public function test_encrypted_backup_round_trips_exactly(): void
    {
        $crypto = new BackupCrypto;
        $sql = "CREATE TABLE `probe` (`id` bigint unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY (`id`));\nINSERT INTO `probe` VALUES (1);\n";

        $envelope = $crypto->encrypt($sql, 'phrase-secrete');

        $this->assertStringNotContainsString('CREATE TABLE', $envelope);
        $this->assertSame($sql, $crypto->decrypt($envelope, 'phrase-secrete'));
    }

    public function test_wrong_passphrase_is_rejected(): void
    {
        $crypto = new BackupCrypto;
        $envelope = $crypto->encrypt('SELECT 1;', 'bonne-phrase');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Phrase secrète incorrecte');

        $crypto->decrypt($envelope, 'mauvaise-phrase');
    }

    public function test_tampered_ciphertext_is_rejected(): void
    {
        $crypto = new BackupCrypto;
        $envelope = $crypto->encrypt('SELECT 1;', 'phrase-secrete');
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($envelope, true, 32, JSON_THROW_ON_ERROR);
        $decoded['ciphertext'] = base64_encode(str_repeat('x', 16));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Phrase secrète incorrecte ou sauvegarde altérée');

        $crypto->decrypt(json_encode($decoded, JSON_THROW_ON_ERROR), 'phrase-secrete');
    }

    public function test_unknown_format_is_rejected(): void
    {
        $crypto = new BackupCrypto;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Format de sauvegarde inconnu');

        $crypto->decrypt('{"format":"other"}', 'phrase-secrete');
    }

    public function test_empty_passphrase_is_rejected(): void
    {
        $crypto = new BackupCrypto;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('phrase secrète');

        $crypto->encrypt('SELECT 1;', '');
    }

    public function test_each_backup_uses_a_fresh_salt_and_iv(): void
    {
        $crypto = new BackupCrypto;

        $first = json_decode($crypto->encrypt('SELECT 1;', 'phrase-secrete'), true, 32, JSON_THROW_ON_ERROR);
        $second = json_decode($crypto->encrypt('SELECT 1;', 'phrase-secrete'), true, 32, JSON_THROW_ON_ERROR);

        $this->assertNotSame($first['salt'], $second['salt']);
        $this->assertNotSame($first['iv'], $second['iv']);
        $this->assertSame(100000, $first['iterations']);
    }
}
