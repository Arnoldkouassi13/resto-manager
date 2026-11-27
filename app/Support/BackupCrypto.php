<?php

declare(strict_types=1);

namespace App\Support;

use JsonException;
use RuntimeException;

final class BackupCrypto
{
    private const FORMAT = 'resto-sql-backup-v1';

    private const CIPHER = 'aes-256-cbc';

    private const ITERATIONS = 100000;

    public function encrypt(string $payload, string $passphrase): string
    {
        if ($passphrase === '') {
            throw new RuntimeException('Une phrase secrète de sauvegarde est obligatoire.');
        }

        $salt = random_bytes(16);
        $iv = random_bytes(16);
        $encryptionKey = $this->deriveKey($passphrase, $salt, 'encryption');
        $authenticationKey = $this->deriveKey($passphrase, $salt, 'authentication');

        $ciphertext = openssl_encrypt($payload, self::CIPHER, $encryptionKey, OPENSSL_RAW_DATA, $iv);

        if ($ciphertext === false) {
            throw new RuntimeException('Le chiffrement de la sauvegarde a échoué.');
        }

        try {
            return json_encode([
                'format' => self::FORMAT,
                'cipher' => self::CIPHER,
                'kdf' => 'pbkdf2-sha256',
                'iterations' => self::ITERATIONS,
                'salt' => base64_encode($salt),
                'iv' => base64_encode($iv),
                'ciphertext' => base64_encode($ciphertext),
                'hmac' => base64_encode(hash_hmac('sha256', $salt.$iv.$ciphertext, $authenticationKey, true)),
                'checksum' => hash('sha256', $payload),
                'size' => strlen($payload),
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('L’enveloppe de sauvegarde n’a pas pu être sérialisée.', 0, $exception);
        }
    }

    public function decrypt(string $contents, string $passphrase): string
    {
        try {
            /** @var mixed $data */
            $data = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('La sauvegarde chiffrée est illisible.', 0, $exception);
        }

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Format de sauvegarde inconnu.');
        }

        $salt = base64_decode((string) ($data['salt'] ?? ''), true);
        $iv = base64_decode((string) ($data['iv'] ?? ''), true);
        $ciphertext = base64_decode((string) ($data['ciphertext'] ?? ''), true);
        $expectedHmac = base64_decode((string) ($data['hmac'] ?? ''), true);

        if ($salt === false || $iv === false || $ciphertext === false || $expectedHmac === false) {
            throw new RuntimeException('Enveloppe de sauvegarde corrompue.');
        }

        $authenticationKey = $this->deriveKey($passphrase, $salt, 'authentication');
        $actualHmac = hash_hmac('sha256', $salt.$iv.$ciphertext, $authenticationKey, true);

        if (! hash_equals($expectedHmac, $actualHmac)) {
            throw new RuntimeException('Phrase secrète incorrecte ou sauvegarde altérée.');
        }

        $encryptionKey = $this->deriveKey($passphrase, $salt, 'encryption');
        $payload = openssl_decrypt($ciphertext, self::CIPHER, $encryptionKey, OPENSSL_RAW_DATA, $iv);

        if ($payload === false) {
            throw new RuntimeException('Le déchiffrement de la sauvegarde a échoué.');
        }

        if (! hash_equals((string) ($data['checksum'] ?? ''), hash('sha256', $payload))) {
            throw new RuntimeException('L’intégrité du SQL restauré n’est pas vérifiée.');
        }

        return $payload;
    }

    private function deriveKey(string $passphrase, string $salt, string $purpose): string
    {
        return hash_pbkdf2('sha256', $passphrase, $salt.'|'.$purpose, self::ITERATIONS, 32, true);
    }
}
