<?php
declare(strict_types=1);

function expectPwa(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$manifestPath = dirname(__DIR__) . '/manifest.webmanifest';
$manifest = json_decode((string) file_get_contents($manifestPath), true, 32, JSON_THROW_ON_ERROR);
expectPwa(($manifest['display'] ?? null) === 'standalone', 'PWA-Modus ist nicht standalone.');
expectPwa(($manifest['start_url'] ?? null) === '/index.php', 'PWA-Startadresse ist ungültig.');
expectPwa(($manifest['scope'] ?? null) === '/', 'PWA-Scope ist nicht die gesamte Website.');
expectPwa(is_array($manifest['icons'] ?? null) && count($manifest['icons']) >= 1, 'PWA-Icon fehlt.');

$index = file_get_contents(dirname(__DIR__) . '/index.php');
expectPwa(is_string($index), 'Startseite konnte nicht gelesen werden.');
expectPwa(str_contains($index, 'viewport-fit=cover'), 'PWA-Viewport nutzt keine Safe-Area.');
expectPwa(str_contains($index, 'manifest.webmanifest'), 'Startseite verweist nicht auf das Manifest.');
expectPwa(str_contains($index, 'assets/pwa.js'), 'PWA-Registrierung fehlt auf der Startseite.');
expectPwa(str_contains($index, 'pwaInstallButton'), 'Installationsaktion fehlt.');

$sw = file_get_contents(dirname(__DIR__) . '/sw.js');
expectPwa(is_string($sw), 'Service Worker konnte nicht gelesen werden.');
expectPwa(str_contains($sw, 'offline.php'), 'Offline-Fallback fehlt.');
expectPwa(str_contains($sw, 'STAVO_CACHE'), 'Service-Worker-Cache fehlt.');

$offline = file_get_contents(dirname(__DIR__) . '/offline.php');
expectPwa(is_string($offline), 'Offline-Seite konnte nicht gelesen werden.');
expectPwa(!str_contains($offline, ' onclick='), 'Offline-Seite verwendet einen CSP-fremden Inline-Handler.');

$css = file_get_contents(dirname(__DIR__) . '/assets/style.css');
expectPwa(is_string($css), 'Stylesheet konnte nicht gelesen werden.');
expectPwa(str_contains($css, '@media (max-width: 480px)'), 'Mobil-Layout fehlt.');
expectPwa(str_contains($css, '@media (orientation: landscape)'), 'Tablet-Querformat fehlt.');
expectPwa(str_contains($css, 'env(safe-area-inset-bottom)'), 'Safe-Area-Unterstützung fehlt.');
expectPwa(str_contains($css, '@media (prefers-reduced-motion: reduce)'), 'Reduced-Motion-Unterstützung fehlt.');

$localization = file_get_contents(dirname(__DIR__) . '/assets/localization.js');
expectPwa(is_string($localization), 'Lokalisierungs-Skript konnte nicht gelesen werden.');
expectPwa(str_contains($localization, 'Intl.DateTimeFormat'), 'Lokale Datum-/Uhrzeitformatierung fehlt.');
expectPwa(str_contains($localization, 'Europe/Vienna') && str_contains($localization, 'Europe/Warsaw'), 'Unterstützte Zeitzonen fehlen.');

$dbSource = file_get_contents(dirname(__DIR__) . '/db_config.php');
expectPwa(
    is_string($dbSource)
    && str_contains($dbSource, 'stavoCountryOptions')
    && str_contains($dbSource, 'stavoTimezoneOptions')
    && str_contains($dbSource, 'stavoApplySchoolTimezone'),
    'Server-/Konfigurationsunterstützung für Länder und Zeitzonen fehlt.'
);

$phpFiles = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS)
);
$buttonsMissingType = [];
foreach ($phpFiles as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    if (str_contains($path, DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR)) {
        continue;
    }
    if (str_contains($path, DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR)) {
        continue;
    }
    $source = file_get_contents($path);
    if (!is_string($source)) {
        continue;
    }
    preg_match_all('/<button\b([^>]*)>/i', $source, $matches);
    foreach ($matches[1] as $attributes) {
        if (preg_match('/\btype\s*=/', $attributes) !== 1) {
            $buttonsMissingType[] = $path;
            break;
        }
    }
}
expectPwa(
    $buttonsMissingType === [],
    'Diese PHP-Seiten enthalten Buttons ohne expliziten Typ: ' . implode(', ', $buttonsMissingType)
);

echo "PWA and responsive shell checks passed.\n";
