<?php
declare(strict_types=1);

function expectWebrootSecurity(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$rootRules = file_get_contents(dirname(__DIR__) . '/.htaccess');
$dataRules = file_get_contents(dirname(__DIR__) . '/data/.htaccess');
$nginxRules = file_get_contents(dirname(__DIR__) . '/docs/nginx-sensitive-paths.conf');
expectWebrootSecurity(
    is_string($rootRules)
    && str_contains($rootRules, '<FilesMatch "^(?:\\.env(?:\\..*)?|.*\\.tmp(?:\\..*)?)$">')
    && str_contains($rootRules, 'Require all denied'),
    'Apache-Regeln müssen .env-Dateien und temporäre Konfigurationsdateien sperren.'
);
expectWebrootSecurity(
    is_string($dataRules)
    && str_contains($dataRules, 'Require all denied')
    && !str_contains($dataRules, 'FilesMatch "\\.(php|json)$"'),
    'Apache muss den gesamten Datenordner sperren, nicht nur PHP- und JSON-Dateien.'
);
expectWebrootSecurity(
    is_string($nginxRules)
    && str_contains($nginxRules, 'location ^~ /data/')
    && str_contains($nginxRules, '\\.env')
    && str_contains($nginxRules, '\\.tmp'),
    'Die Nginx-Härtungsregeln müssen dieselben sensiblen Pfade sperren.'
);

echo "Webroot security checks passed.\n";
