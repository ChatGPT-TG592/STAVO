<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/backup_crypto.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 3) {
    fwrite(STDERR, "Verwendung: STAVO_BACKUP_PASSWORD=<Passwort> php scripts/decrypt-backup.php <backup.stavo> <ausgabe.json>\n");
    exit(2);
}

$sourcePath = realpath($argv[1]);
$outputDirectory = realpath(dirname($argv[2]));
$outputName = basename($argv[2]);
$password = getenv('STAVO_BACKUP_PASSWORD');
if (
    !is_string($sourcePath) || !is_file($sourcePath) || !is_readable($sourcePath)
    || !is_string($outputDirectory) || !is_dir($outputDirectory) || !is_writable($outputDirectory)
    || $outputName === '' || $outputName === '.' || $outputName === '..'
    || !is_string($password) || $password === ''
) {
    fwrite(STDERR, "Eingabe, Ausgabeordner oder Passwortkonfiguration ist ungültig.\n");
    exit(2);
}

$outputPath = $outputDirectory . DIRECTORY_SEPARATOR . $outputName;
if (file_exists($outputPath) || $sourcePath === $outputPath) {
    fwrite(STDERR, "Die Ausgabedatei existiert bereits oder verweist auf das Backup.\n");
    exit(2);
}
$size = filesize($sourcePath);
if (!is_int($size) || $size < 1 || $size > 536870912) {
    fwrite(STDERR, "Die Backup-Datei ist leer oder überschreitet das Limit von 512 MiB.\n");
    exit(2);
}

$envelope = file_get_contents($sourcePath);
if (!is_string($envelope)) {
    fwrite(STDERR, "Die Backup-Datei konnte nicht gelesen werden.\n");
    exit(1);
}

try {
    $plaintext = stavoDecryptBackup($envelope, $password);
} catch (InvalidArgumentException | RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
} finally {
    putenv('STAVO_BACKUP_PASSWORD');
}

umask(0077);
$output = @fopen($outputPath, 'x');
if ($output === false) {
    fwrite(STDERR, "Die neue Ausgabedatei konnte nicht sicher angelegt werden.\n");
    exit(1);
}
$written = fwrite($output, $plaintext);
$closed = fclose($output);
if ($written !== strlen($plaintext) || !$closed || !chmod($outputPath, 0600)) {
    unlink($outputPath);
    fwrite(STDERR, "Die entschlüsselte Datei konnte nicht sicher geschrieben werden.\n");
    exit(1);
}

fwrite(STDOUT, "Backup entschlüsselt; die JSON-Datei ist nur für den ausführenden Benutzer lesbar.\n");
