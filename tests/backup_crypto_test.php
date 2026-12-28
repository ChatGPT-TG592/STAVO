<?php
declare(strict_types=1);

require dirname(__DIR__) . '/backup_crypto.php';

function expectBackupCrypto(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$plaintext = json_encode([
    'exported_at' => '2026-12-28T20:00:00+00:00',
    'students' => [['display_name' => 'Private test record']],
], JSON_THROW_ON_ERROR);
$password = 'a-long-backup-password-2026';
$envelopeJson = stavoEncryptBackup($plaintext, $password);
$envelope = json_decode($envelopeJson, true, 32, JSON_THROW_ON_ERROR);
expectBackupCrypto(($envelope['format'] ?? null) === 'STAVO_ENCRYPTED_BACKUP', 'Backup-Envelope fehlt.');
expectBackupCrypto(!str_contains($envelopeJson, 'Private test record'), 'Backup-Inhalt liegt im Envelope im Klartext.');
expectBackupCrypto(stavoDecryptBackup($envelopeJson, $password) === $plaintext, 'Backup-Roundtrip ist fehlgeschlagen.');

$wrongPasswordRejected = false;
try {
    stavoDecryptBackup($envelopeJson, 'incorrect-backup-password');
} catch (RuntimeException) {
    $wrongPasswordRejected = true;
}
expectBackupCrypto($wrongPasswordRejected, 'Ein falsches Backup-Passwort wurde akzeptiert.');

$tamperedEnvelope = $envelope;
$ciphertext = base64_decode($tamperedEnvelope['ciphertext'], true);
expectBackupCrypto(is_string($ciphertext) && $ciphertext !== '', 'Test-Envelope enthält keinen Ciphertext.');
$ciphertext[0] = chr(ord($ciphertext[0]) ^ 1);
$tamperedEnvelope['ciphertext'] = base64_encode($ciphertext);
$tamperedBackupRejected = false;
try {
    stavoDecryptBackup(json_encode($tamperedEnvelope, JSON_THROW_ON_ERROR), $password);
} catch (RuntimeException) {
    $tamperedBackupRejected = true;
}
expectBackupCrypto($tamperedBackupRejected, 'Ein manipuliertes Backup wurde akzeptiert.');

$shortPasswordRejected = false;
try {
    stavoEncryptBackup($plaintext, 'too-short');
} catch (InvalidArgumentException) {
    $shortPasswordRejected = true;
}
expectBackupCrypto($shortPasswordRejected, 'Ein zu kurzes Backup-Passwort wurde akzeptiert.');

$testDirectory = sys_get_temp_dir() . '/stavo-backup-test-' . bin2hex(random_bytes(8));
expectBackupCrypto(mkdir($testDirectory, 0700), 'Testverzeichnis konnte nicht angelegt werden.');
$backupPath = $testDirectory . '/input.stavo';
$outputPath = $testDirectory . '/output.json';
file_put_contents($backupPath, $envelopeJson);
putenv('STAVO_BACKUP_PASSWORD=' . $password);
$runDecrypt = static function (string $destination) use ($backupPath): array {
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/scripts/decrypt-backup.php', $backupPath, $destination],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Entschlüsselungsprozess konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
};
try {
    [$exitCode] = $runDecrypt($outputPath);
    expectBackupCrypto($exitCode === 0, 'CLI-Entschlüsselung ist fehlgeschlagen.');
    expectBackupCrypto(file_get_contents($outputPath) === $plaintext, 'CLI-Ausgabe weicht vom Backup ab.');
    expectBackupCrypto((fileperms($outputPath) & 0777) === 0600, 'CLI-Ausgabe hat unsichere Dateirechte.');
    [$overwriteExitCode] = $runDecrypt($outputPath);
    expectBackupCrypto($overwriteExitCode === 2, 'CLI hat eine vorhandene Ausgabedatei überschrieben.');
} finally {
    putenv('STAVO_BACKUP_PASSWORD');
    unlink($backupPath);
    if (is_file($outputPath)) {
        unlink($outputPath);
    }
    rmdir($testDirectory);
}
echo "Backup crypto checks passed.\n";
