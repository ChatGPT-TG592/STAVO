<?php
declare(strict_types=1);

require dirname(__DIR__) . '/auth_security.php';

function expectAuthSecurity(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$secret = '12345678901234567890';
$base32 = stavoBase32Encode($secret);
expectAuthSecurity(stavoBase32Decode($base32) === $secret, 'Base32-Roundtrip ist fehlgeschlagen.');
expectAuthSecurity(
    stavoTotpMatchedCounter('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '287082', 59) === 1,
    'TOTP-RFC-Testvektor ist fehlgeschlagen.'
);
expectAuthSecurity(stavoTotpMatchedCounter($base32, '000000', 59) === null, 'Ungültiger TOTP-Code wurde akzeptiert.');
expectAuthSecurity(
    !stavoSessionPasswordGenerationMatches([], 'admin', 2),
    'Sitzung ohne Generationenmarker darf nach einem Passwort-Reset nicht gültig bleiben.'
);
expectAuthSecurity(
    !stavoSessionPasswordGenerationMatches(['admin' => 1], 'admin', 2),
    'Sitzung mit veralteter Passwortgeneration wurde akzeptiert.'
);
expectAuthSecurity(
    stavoSessionPasswordGenerationMatches(['admin' => '2'], 'admin', 2),
    'Aktuelle Passwortgeneration wurde abgelehnt.'
);

$originalAppKey = getenv('STAVO_APP_KEY');
putenv('STAVO_APP_KEY=' . base64_encode(random_bytes(32)));
$encrypted = stavoEncryptMfaSecret($base32);
expectAuthSecurity(stavoDecryptMfaSecret($encrypted) === $base32, 'Verschlüsseltes MFA-Geheimnis konnte nicht entschlüsselt werden.');
expectAuthSecurity(stavoDecryptMfaSecret('v1:invalid') === null, 'Beschädigter MFA-Datensatz wurde akzeptiert.');
$recovery = stavoGenerateRecoveryCodes();
expectAuthSecurity(count($recovery['codes']) === 10 && count($recovery['hashes']) === 10, 'Es wurden nicht zehn Wiederherstellungscodes erzeugt.');
expectAuthSecurity(password_verify($recovery['codes'][0], $recovery['hashes'][0]), 'Wiederherstellungscode-Hash ist ungültig.');
if ($originalAppKey === false) {
    putenv('STAVO_APP_KEY');
} else {
    putenv('STAVO_APP_KEY=' . $originalAppKey);
}

echo "Authentication security checks passed.\n";
