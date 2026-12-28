<?php
declare(strict_types=1);

require dirname(__DIR__) . '/db_config.php';

function expectSessionSecurity(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$phpFiles = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS)
);
foreach ($phpFiles as $file) {
    if (
        !$file->isFile()
        || $file->getExtension() !== 'php'
        || $file->getPathname() === __FILE__
        || str_contains($file->getPathname(), DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR)
        || str_contains($file->getPathname(), DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR)
    ) {
        continue;
    }

    $rootHtaccess = file_get_contents(dirname(__DIR__) . '/.htaccess');
    expectSessionSecurity(
        is_string($rootHtaccess)
        && str_contains($rootHtaccess, 'Options -Indexes')
        && str_contains($rootHtaccess, 'tests|scripts|docs|\\.github|\\.git'),
        'Apache-Verzeichnisse für interne Projektdateien sind nicht gesperrt.'
    );

    $profileSource = file_get_contents(dirname(__DIR__) . '/profile.php');
    expectSessionSecurity(
        is_string($profileSource)
        && str_contains($profileSource, 'change_own_password')
        && str_contains($profileSource, 'stavoReencodeUploadedPhoto'),
        'Profil muss Passwortwechsel und sichere Foto-Verarbeitung anbieten.'
    );

    $adminSource = file_get_contents(dirname(__DIR__) . '/admin.php');
    expectSessionSecurity(
        is_string($adminSource)
        && str_contains($adminSource, 'Nur ein aktiver Admin darf Admin-Accounts anlegen.')
        && str_contains($adminSource, 'reset_user_password'),
        'Admin-Rollen und Passwort-Reset sind nicht serverseitig abgesichert.'
    );
    $source = file_get_contents($file->getPathname());
    if (!is_string($source)) {
        throw new RuntimeException('PHP-Datei konnte für den CSP-Test nicht gelesen werden.');
    }
    preg_match_all('/<script\b([^>]*)>/i', $source, $scriptTags);
    foreach ($scriptTags[1] as $attributes) {
        if (preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/i', $attributes, $sourceAttribute) === 1) {
            $sourceUrl = parse_url($sourceAttribute[2]);
            expectSessionSecurity(
                is_array($sourceUrl) && !isset($sourceUrl['scheme']) && !isset($sourceUrl['host']),
                'Script-Elemente dürfen keine fremden Quellen laden: ' . $file->getPathname()
            );
            continue;
        }
        expectSessionSecurity(
            preg_match('/\bnonce\s*=/i', $attributes) === 1,
            'Ein Script-Element besitzt keine CSP-Nonce: ' . $file->getPathname()
        );
    }
    expectSessionSecurity(
        preg_match('/\son[a-zA-Z]+\s*=/i', $source) !== 1,
        'Inline-Eventhandler sind nicht mit der CSP kompatibel: ' . $file->getPathname()
    );
    if (preg_match('/\bdata-(?:confirm|print)\b/i', $source) === 1) {
        expectSessionSecurity(
            str_contains($source, 'assets/security-ui.js'),
            'CSP-Interaktionen benötigen security-ui.js: ' . $file->getPathname()
        );
    }
}

$originalProxyTrust = getenv('STAVO_TRUST_PROXY_HEADERS');
$_SERVER['HTTPS'] = 'off';
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
putenv('STAVO_TRUST_PROXY_HEADERS=0');
expectSessionSecurity(!stavoRequestIsHttps(), 'Nicht vertrauenswürdige Proxy-Header dürfen TLS nicht vortäuschen.');
putenv('STAVO_TRUST_PROXY_HEADERS=1');
expectSessionSecurity(stavoRequestIsHttps(), 'Konfigurierte vertrauenswürdige TLS-Proxy-Header werden erkannt.');
if ($originalProxyTrust === false) {
    putenv('STAVO_TRUST_PROXY_HEADERS');
} else {
    putenv('STAVO_TRUST_PROXY_HEADERS=' . $originalProxyTrust);
}
unset($_SERVER['HTTP_X_FORWARDED_PROTO']);

$httpsScript = 'require ' . var_export(dirname(__DIR__) . '/db_config.php', true)
    . '; $_SERVER["HTTPS"] = "off"; $_SERVER["SERVER_PORT"] = "80"; stavoStartSession(); echo "HTTPS gate failed";';
putenv('STAVO_REQUIRE_HTTPS=1');
$httpsProcess = proc_open(
    [PHP_BINARY, '-r', $httpsScript],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $httpsPipes
);
putenv('STAVO_REQUIRE_HTTPS');
if (!is_resource($httpsProcess)) {
    throw new RuntimeException('HTTPS-Gate-Testprozess konnte nicht gestartet werden.');
}
fclose($httpsPipes[0]);
$httpsOutput = stream_get_contents($httpsPipes[1]);
$httpsError = stream_get_contents($httpsPipes[2]);
fclose($httpsPipes[1]);
fclose($httpsPipes[2]);
$httpsExitCode = proc_close($httpsProcess);
expectSessionSecurity(
    $httpsExitCode === 0 && $httpsOutput === 'STAVO ist für diese Installation auf HTTPS beschränkt.',
    'STAVO_REQUIRE_HTTPS muss eine unverschlüsselte Anfrage vor dem Sessionstart ablehnen: ' . $httpsError
);

session_save_path(sys_get_temp_dir());
$expiredSessionId = 'stavo' . bin2hex(random_bytes(8));
session_id($expiredSessionId);
session_start();
$setupToken = stavoSetupCsrfToken();
$_POST['csrf_token'] = $setupToken;
expectSessionSecurity(stavoVerifySetupCsrfToken(), 'Gültiges Setup-CSRF-Token wurde abgelehnt.');
$_POST['csrf_token'] = 'invalid-token';
expectSessionSecurity(!stavoVerifySetupCsrfToken(), 'Ungültiges Setup-CSRF-Token wurde akzeptiert.');
unset($_POST['csrf_token']);
ob_start();
renderStavoSetupPage([], '127.0.0.1', 'stavo', 'stavo', 'admin', true);
$adminSetupMarkup = ob_get_clean();
expectSessionSecurity(
    str_contains($adminSetupMarkup, 'name="csrf_token"')
    && !str_contains($adminSetupMarkup, 'name="db_pass"'),
    'Admin-Ersteinrichtung muss CSRF-geschützt sein und darf kein DB-Passwort rendern.'
);
$_SESSION['stavo_db_user'] = 'admin';
$_SESSION['stavo_auth_started_at'] = time() - 50000;
$_SESSION['stavo_last_activity_at'] = time() - 50000;
session_write_close();

$_SERVER['PHP_SELF'] = '/admin.php';
session_id($expiredSessionId);
stavoStartSession();
expectSessionSecurity(!isset($_SESSION['stavo_db_user']), 'Abgelaufene Anmeldung wurde nicht entfernt.');
expectSessionSecurity((bool) preg_match('/^[a-f0-9]{32}$/', stavoCspNonce()), 'CSP-Nonce hat ein ungültiges Format.');
expectSessionSecurity(session_get_cookie_params()['secure'] === false, 'HTTP darf keine Secure-Cookie-Erkennung vortäuschen.');
$activeSessionId = session_id();
session_write_close();

$_SERVER['HTTPS'] = 'on';
session_id($activeSessionId);
stavoStartSession();
expectSessionSecurity(session_get_cookie_params()['secure'] === true, 'HTTPS muss Secure-Cookies aktivieren.');
session_write_close();
$_SERVER['HTTPS'] = 'off';

session_id($activeSessionId);
session_start();
$_SESSION['stavo_teacher_user'] = 'lehrkraft';
$_SESSION['stavo_auth_started_at'] = time();
$_SESSION['stavo_last_activity_at'] = time() - 10;
session_write_close();

$_SERVER['PHP_SELF'] = '/api_sync.php';
session_id($activeSessionId);
stavoStartSession();
$activityBeforePoll = (int) $_SESSION['stavo_last_activity_at'];
expectSessionSecurity($activityBeforePoll < time() - 1, 'API-Polling darf keine Sitzung als aktiv behandeln.');
session_write_close();

$_SERVER['PHP_SELF'] = '/teachers.php';
session_id($activeSessionId);
stavoStartSession();
expectSessionSecurity(
    (int) $_SESSION['stavo_last_activity_at'] >= $activityBeforePoll,
    'Interaktive Anfragen müssen die Aktivitätszeit aktualisieren.'
);
session_destroy();

foreach ([$expiredSessionId, $activeSessionId] as $sessionIdToClean) {
    $sessionFile = session_save_path() . '/sess_' . $sessionIdToClean;
    if (is_file($sessionFile) && !unlink($sessionFile)) {
        throw new RuntimeException('Test-Sessiondatei konnte nicht entfernt werden.');
    }
}
echo "Session security checks passed.\n";
