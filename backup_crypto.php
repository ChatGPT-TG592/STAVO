<?php
declare(strict_types=1);

function stavoEncryptBackup(string $plaintext, string $password): string
{
    if (mb_strlen($password, 'UTF-8') < 14) {
        throw new InvalidArgumentException('Das Backup-Passwort muss mindestens 14 Zeichen lang sein.');
    }
    $salt = random_bytes(16);
    $nonce = random_bytes(12);
    $key = hash_pbkdf2('sha256', $password, $salt, 600000, 32, true);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $plaintext,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        'STAVO-JSON-BACKUP-v1',
        16
    );
    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        throw new RuntimeException('Der Backup-Inhalt konnte nicht verschlüsselt werden.');
    }

    $envelope = json_encode([
        'format' => 'STAVO_ENCRYPTED_BACKUP',
        'version' => 1,
        'kdf' => 'PBKDF2-HMAC-SHA256',
        'iterations' => 600000,
        'cipher' => 'AES-256-GCM',
        'salt' => base64_encode($salt),
        'nonce' => base64_encode($nonce),
        'tag' => base64_encode($tag),
        'ciphertext' => base64_encode($ciphertext),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    return $envelope;
}

function stavoDecryptBackup(string $envelopeJson, string $password): string
{
    try {
        $envelope = json_decode($envelopeJson, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new InvalidArgumentException('Die Backup-Datei ist kein gültiges STAVO-Backup.', 0, $exception);
    }
    if (
        !is_array($envelope)
        || ($envelope['format'] ?? null) !== 'STAVO_ENCRYPTED_BACKUP'
        || ($envelope['version'] ?? null) !== 1
        || ($envelope['kdf'] ?? null) !== 'PBKDF2-HMAC-SHA256'
        || ($envelope['iterations'] ?? null) !== 600000
        || ($envelope['cipher'] ?? null) !== 'AES-256-GCM'
    ) {
        throw new InvalidArgumentException('Backup-Format oder Kryptografieparameter werden nicht unterstützt.');
    }
    $salt = base64_decode((string) ($envelope['salt'] ?? ''), true);
    $nonce = base64_decode((string) ($envelope['nonce'] ?? ''), true);
    $tag = base64_decode((string) ($envelope['tag'] ?? ''), true);
    $ciphertext = base64_decode((string) ($envelope['ciphertext'] ?? ''), true);
    if (
        !is_string($salt) || strlen($salt) !== 16
        || !is_string($nonce) || strlen($nonce) !== 12
        || !is_string($tag) || strlen($tag) !== 16
        || !is_string($ciphertext) || $ciphertext === ''
    ) {
        throw new InvalidArgumentException('Backup-Datei ist unvollständig oder beschädigt.');
    }

    $key = hash_pbkdf2('sha256', $password, $salt, 600000, 32, true);
    $plaintext = openssl_decrypt(
        $ciphertext,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        'STAVO-JSON-BACKUP-v1'
    );
    if (!is_string($plaintext)) {
        throw new RuntimeException('Backup-Passwort falsch oder Datei manipuliert.');
    }
    try {
        $decoded = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('Entschlüsselter Backup-Inhalt ist ungültig.', 0, $exception);
    }
    if (!is_array($decoded)) {
        throw new RuntimeException('Entschlüsselter Backup-Inhalt hat ein unerwartetes Format.');
    }
    return $plaintext;
}
