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
expectAuthSecurity(
    !stavoMfaEnabledForAccount('admin', null)
    && !stavoMfaEnabledForAccount('teacher', '')
    && stavoMfaEnabledForAccount('admin', 'encrypted-secret')
    && stavoMfaEnabledForAccount('student', 'encrypted-secret'),
    'MFA muss optional sein und nur für Konten mit eingerichtetem Geheimnis abgefragt werden.'
);
expectAuthSecurity(
    stavoFormatLoginRateLimitWait(1) === '1 Minute'
    && stavoFormatLoginRateLimitWait(60) === '1 Minute'
    && stavoFormatLoginRateLimitWait(3600) === '60 Minuten'
    && stavoFormatLoginRateLimitWait(0) === 'jetzt',
    'Die Sperrmeldung muss die tatsächliche verbleibende Wartezeit korrekt formatieren.'
);

$_SESSION = ['stavo_mfa_pending_secret' => 'EXPOSED_SETUP_SECRET'];
expectAuthSecurity(
    stavoPendingMfaEnrollmentSecret(false) === null && !isset($_SESSION['stavo_mfa_pending_secret']),
    'Ein MFA-Einrichtungsschlüssel darf ohne STAVO_APP_KEY nicht bestehen bleiben oder angezeigt werden.'
);
$pendingSecret = stavoPendingMfaEnrollmentSecret(true);
expectAuthSecurity(
    is_string($pendingSecret) && strlen($pendingSecret) === 32
    && stavoBase32Decode($pendingSecret) !== null
    && stavoPendingMfaEnrollmentSecret(true) === $pendingSecret,
    'Ein gültiger MFA-Einrichtungsschlüssel muss sicher erzeugt und während des Einrichtungsablaufs wiederverwendet werden.'
);

$keyDirectory = sys_get_temp_dir() . '/stavo-app-key-test-' . bin2hex(random_bytes(8));
try {
    $generatedAppKey = stavoCreateAppKeyFile($keyDirectory);
    $storedAppKey = stavoReadStoredAppKey($keyDirectory);
    expectAuthSecurity(
        is_string($storedAppKey)
        && hash_equals($generatedAppKey, $storedAppKey)
        && strlen((string) base64_decode($generatedAppKey, true)) === 32,
        'Der automatisch erzeugte STAVO_APP_KEY muss dauerhaft und im erwarteten Format gespeichert werden.'
    );
    expectAuthSecurity(
        stavoCreateAppKeyFile($keyDirectory) === $generatedAppKey,
        'Ein vorhandener STAVO_APP_KEY darf beim erneuten Aufruf nicht rotiert werden.'
    );
    clearstatcache(true, $keyDirectory . '/app-key.php');
    expectAuthSecurity(
        (fileperms($keyDirectory . '/app-key.php') & 0077) === 0,
        'Die gespeicherte STAVO-Schlüsseldatei muss nur für den Dateieigentümer zugänglich sein.'
    );
} finally {
    foreach (['app-key.php', 'app-key-lock.php'] as $keyFile) {
        if (is_file($keyDirectory . '/' . $keyFile)) {
            unlink($keyDirectory . '/' . $keyFile);
        }
    }
    if (is_dir($keyDirectory)) {
        rmdir($keyDirectory);
    }
}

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
