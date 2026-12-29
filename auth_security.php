<?php
declare(strict_types=1);

function stavoAppEncryptionKey(): string
{
    $encoded = stavoConfiguredAppKey();
    if ($encoded === null) {
        throw new RuntimeException('Der STAVO_APP_KEY wurde noch nicht eingerichtet.');
    }

    return hash_hkdf('sha256', stavoDecodeAppKey($encoded), 32, 'STAVO-MFA-encryption-v1');
}

function stavoDecodeAppKey(string $encoded): string
{
    $key = base64_decode($encoded, true);
    if (!is_string($key) || strlen($key) !== 32) {
        throw new RuntimeException('STAVO_APP_KEY muss Base64 aus genau 32 Zufallsbytes enthalten.');
    }
    return $key;
}

function stavoAppKeyStorageDirectory(): string
{
    return defined('STAVO_DATA_DIR') ? STAVO_DATA_DIR : __DIR__ . '/data';
}

function stavoReadStoredAppKey(?string $directory = null): ?string
{
    $path = rtrim($directory ?? stavoAppKeyStorageDirectory(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'app-key.php';
    if (!file_exists($path)) {
        return null;
    }
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Die gespeicherte STAVO-Schlüsseldatei ist nicht lesbar; prüfe Dateirechte und Backup.');
    }

    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($path, true);
    }
    $encoded = require $path;
    if (!is_string($encoded)) {
        throw new RuntimeException('Die gespeicherte STAVO-Schlüsseldatei ist ungültig; stelle ein geprüftes Backup wieder her.');
    }
    stavoDecodeAppKey($encoded);

    return $encoded;
}

function stavoConfiguredAppKey(): ?string
{
    $environmentKey = getenv('STAVO_APP_KEY');
    if (is_string($environmentKey) && $environmentKey !== '') {
        stavoDecodeAppKey($environmentKey);
    } else {
        $environmentKey = null;
    }

    $storedKey = stavoReadStoredAppKey();
    if (
        $environmentKey !== null
        && $storedKey !== null
        && !hash_equals($storedKey, $environmentKey)
    ) {
        throw new RuntimeException('STAVO_APP_KEY stimmt nicht mit dem gespeicherten Schlüssel überein. Stelle den ursprünglichen Schlüssel wieder her.');
    }

    return $environmentKey ?? $storedKey;
}

function stavoCreateAppKeyFile(?string $directory = null): string
{
    $directory ??= stavoAppKeyStorageDirectory();
    if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Der STAVO-Schlüssel konnte nicht erstellt werden: data/ ist nicht beschreibbar.');
    }

    $keyPath = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'app-key.php';
    $lockPath = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'app-key-lock.php';
    $previousUmask = umask(0077);
    $lock = @fopen($lockPath, 'c');
    umask($previousUmask);
    if (!is_resource($lock)) {
        throw new RuntimeException('Der STAVO-Schlüssel konnte nicht sicher erstellt werden: data/ ist nicht beschreibbar.');
    }

    @chmod($lockPath, 0600);
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        throw new RuntimeException('Der STAVO-Schlüssel konnte nicht sicher gesperrt werden.');
    }

    try {
        $storedKey = stavoReadStoredAppKey($directory);
        if ($storedKey !== null) {
            return $storedKey;
        }

        $encoded = base64_encode(random_bytes(32));
        $temporaryPath = $keyPath . '.tmp.' . bin2hex(random_bytes(8)) . '.php';
        $previousUmask = umask(0077);
        try {
            $contents = "<?php\ndeclare(strict_types=1);\n\nreturn " . var_export($encoded, true) . ";\n";
            $written = file_put_contents($temporaryPath, $contents, LOCK_EX);
            if ($written !== strlen($contents) || !@chmod($temporaryPath, 0600)) {
                throw new RuntimeException('Die geschützte STAVO-Schlüsseldatei konnte nicht geschrieben werden.');
            }
            if (!@rename($temporaryPath, $keyPath)) {
                throw new RuntimeException('Die geschützte STAVO-Schlüsseldatei konnte nicht gespeichert werden.');
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($keyPath, true);
            }
        } finally {
            umask($previousUmask);
            if (is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }

        return $encoded;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function stavoEnsureAppEncryptionKey(PDO $db): bool
{
    if (stavoConfiguredAppKey() !== null) {
        return false;
    }

    $existingMfaStmt = $db->query(
        "SELECT COUNT(*) FROM `stavo_users`
         WHERE `mfa_secret_enc` IS NOT NULL AND `mfa_secret_enc` <> ''"
    );
    if ((int) $existingMfaStmt->fetchColumn() > 0) {
        throw new RuntimeException('Der STAVO_APP_KEY fehlt, obwohl bereits MFA-Geheimnisse gespeichert sind. Stelle den ursprünglichen Schlüssel aus dem Backup wieder her.');
    }

    stavoCreateAppKeyFile();
    return true;
}

function stavoEncryptMfaSecret(string $secret): string
{
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $secret,
        'aes-256-gcm',
        stavoAppEncryptionKey(),
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        'STAVO-MFA-v1',
        16
    );
    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        throw new RuntimeException('Der MFA-Schlüssel konnte nicht verschlüsselt werden.');
    }
    return 'v1:' . base64_encode($nonce . $tag . $ciphertext);
}

function stavoDecryptMfaSecret(string $encrypted): ?string
{
    if (!str_starts_with($encrypted, 'v1:')) {
        return null;
    }
    $payload = base64_decode(substr($encrypted, 3), true);
    if (!is_string($payload) || strlen($payload) < 29) {
        return null;
    }
    $plaintext = openssl_decrypt(
        substr($payload, 28),
        'aes-256-gcm',
        stavoAppEncryptionKey(),
        OPENSSL_RAW_DATA,
        substr($payload, 0, 12),
        substr($payload, 12, 16),
        'STAVO-MFA-v1'
    );
    return is_string($plaintext) ? $plaintext : null;
}

function stavoBase32Encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($data) as $byte) {
        $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
    }
    $encoded = '';
    foreach (str_split($bits, 5) as $chunk) {
        $encoded .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
    }
    return $encoded;
}

function stavoBase32Decode(string $encoded): ?string
{
    $value = strtoupper(preg_replace('/[\s=-]+/', '', $encoded) ?? '');
    if ($value === '' || preg_match('/^[A-Z2-7]+$/', $value) !== 1) {
        return null;
    }
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($value) as $character) {
        $position = strpos($alphabet, $character);
        if (!is_int($position)) {
            return null;
        }
        $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
    }
    $bytes = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $bytes .= chr(bindec($chunk));
        }
    }
    return $bytes !== '' ? $bytes : null;
}

function stavoTotpMatchedCounter(string $base32Secret, string $code, ?int $timestamp = null): ?int
{
    if (preg_match('/^\d{6}$/', $code) !== 1) {
        return null;
    }
    $secret = stavoBase32Decode($base32Secret);
    if (!is_string($secret)) {
        return null;
    }
    $counter = intdiv($timestamp ?? time(), 30);
    for ($offset = -1; $offset <= 1; $offset++) {
        $candidate = $counter + $offset;
        if ($candidate < 0) {
            continue;
        }
        $counterBytes = pack('N2', intdiv($candidate, 4294967296), $candidate % 4294967296);
        $hash = hash_hmac('sha1', $counterBytes, $secret, true);
        $offsetByte = ord($hash[strlen($hash) - 1]) & 0x0f;
        $binaryCode = (
            ((ord($hash[$offsetByte]) & 0x7f) << 24)
            | ((ord($hash[$offsetByte + 1]) & 0xff) << 16)
            | ((ord($hash[$offsetByte + 2]) & 0xff) << 8)
            | (ord($hash[$offsetByte + 3]) & 0xff)
        ) % 1000000;
        if (hash_equals(str_pad((string) $binaryCode, 6, '0', STR_PAD_LEFT), $code)) {
            return $candidate;
        }
    }
    return null;
}

function stavoGenerateRecoveryCodes(): array
{
    $codes = [];
    $hashes = [];
    for ($index = 0; $index < 10; $index++) {
        $raw = strtoupper(bin2hex(random_bytes(6)));
        $code = substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 4);
        $hash = password_hash($code, PASSWORD_DEFAULT);
        if (!is_string($hash)) {
            throw new RuntimeException('Ein MFA-Wiederherstellungscode konnte nicht sicher gespeichert werden.');
        }
        $codes[] = $code;
        $hashes[] = $hash;
    }
    return ['codes' => $codes, 'hashes' => $hashes];
}

function stavoMfaCsrfToken(): string
{
    if (!is_string($_SESSION['stavo_mfa_csrf'] ?? null)) {
        $_SESSION['stavo_mfa_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['stavo_mfa_csrf'];
}

function stavoMfaVerifyCsrf(): bool
{
    $expected = $_SESSION['stavo_mfa_csrf'] ?? null;
    $provided = $_POST['csrf_token'] ?? null;
    return is_string($expected) && is_string($provided) && hash_equals($expected, $provided);
}

function stavoBeginMfaChallenge(string $username, string $context, bool $allowEnrollment = false): void
{
    if (!in_array($context, ['admin', 'teacher', 'hub', 'student_parent'], true)) {
        throw new InvalidArgumentException('Ungültiger MFA-Anmeldekontext.');
    }
    session_regenerate_id(true);
    $_SESSION['stavo_mfa_pending_user'] = strtolower(trim($username));
    $_SESSION['stavo_mfa_pending_context'] = $context;
    $_SESSION['stavo_mfa_pending_started_at'] = time();
    if ($allowEnrollment) {
        $_SESSION['stavo_mfa_enrollment_allowed'] = true;
    } else {
        unset($_SESSION['stavo_mfa_enrollment_allowed']);
    }
    unset($_SESSION['stavo_mfa_pending_secret'], $_SESSION['stavo_mfa_recovery_codes']);
    $_SESSION['stavo_mfa_csrf'] = bin2hex(random_bytes(32));
}

function stavoPendingMfaEnrollmentSecret(bool $mfaConfigured): ?string
{
    if (!$mfaConfigured) {
        unset($_SESSION['stavo_mfa_pending_secret']);
        return null;
    }

    if (!is_string($_SESSION['stavo_mfa_pending_secret'] ?? null)) {
        $_SESSION['stavo_mfa_pending_secret'] = stavoBase32Encode(random_bytes(20));
    }

    return $_SESSION['stavo_mfa_pending_secret'];
}

function stavoMfaEnabledForAccount(string $role, ?string $encryptedSecret): bool
{
    return $role !== '' && $encryptedSecret !== null && $encryptedSecret !== '';
}

function stavoUserRequiresMfa(PDO $db, string $username): bool
{
    $stmt = $db->prepare(
        "SELECT `role`, `mfa_secret_enc` FROM `stavo_users`
         WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1"
    );
    $stmt->execute([':username' => strtolower(trim($username))]);
    $account = $stmt->fetch();
    if (!is_array($account)) {
        return false;
    }
    $encryptedSecret = is_string($account['mfa_secret_enc'] ?? null)
        ? (string) $account['mfa_secret_enc']
        : null;
    return stavoMfaEnabledForAccount(strtolower((string) ($account['role'] ?? '')), $encryptedSecret);
}

function stavoSessionPasswordGenerationMatches(array $sessionGenerations, string $username, int $accountGeneration): bool
{
    $sessionGeneration = $sessionGenerations[strtolower(trim($username))] ?? null;
    return (is_int($sessionGeneration) || (is_string($sessionGeneration) && ctype_digit($sessionGeneration)))
        && (int) $sessionGeneration === $accountGeneration;
}

function stavoEnforceMfaSession(PDO $db): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $tableStmt = $db->prepare(
        "SELECT 1 FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'stavo_users' LIMIT 1"
    );
    $tableStmt->execute();
    if (!$tableStmt->fetchColumn()) {
        return;
    }
    $generationColumnStmt = $db->prepare(
        "SELECT 1 FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'stavo_users'
           AND column_name = 'password_session_generation' LIMIT 1"
    );
    $generationColumnStmt->execute();
    if (!$generationColumnStmt->fetchColumn()) {
        return;
    }
    $contexts = [
        'stavo_db_user' => null,
        'stavo_teacher_user' => 'stavo_teacher_role',
        'stavo_hub_user' => 'stavo_hub_role',
        'stavo_sp_user' => 'stavo_sp_role',
    ];
    $verifiedUsers = is_array($_SESSION['stavo_mfa_authenticated_users'] ?? null)
        ? $_SESSION['stavo_mfa_authenticated_users']
        : [];
    $changed = false;
    foreach ($contexts as $userKey => $roleKey) {
        $username = $_SESSION[$userKey] ?? null;
        if (!is_string($username) || $username === '') {
            continue;
        }
        $accountStmt = $db->prepare(
            "SELECT `role`, `password_session_generation` FROM `stavo_users`
             WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1"
        );
        $accountStmt->execute([':username' => strtolower(trim($username))]);
        $account = $accountStmt->fetch();
        if (!is_array($account)) {
            unset($_SESSION[$userKey]);
            if ($roleKey !== null) {
                unset($_SESSION[$roleKey]);
            }
            $changed = true;
            continue;
        }
        $sessionGenerations = is_array($_SESSION['stavo_password_generations'] ?? null)
            ? $_SESSION['stavo_password_generations']
            : [];
        if (!stavoSessionPasswordGenerationMatches(
            $sessionGenerations,
            $username,
            (int) $account['password_session_generation']
        )) {
            unset($_SESSION[$userKey]);
            if ($roleKey !== null) {
                unset($_SESSION[$roleKey]);
            }
            unset($_SESSION['stavo_password_generations'][strtolower(trim($username))]);
            $changed = true;
            continue;
        }
        if (!stavoUserRequiresMfa($db, $username)) {
            continue;
        }
        if (empty($verifiedUsers[strtolower($username)])) {
            unset($_SESSION[$userKey]);
            if ($roleKey !== null) {
                unset($_SESSION[$roleKey]);
            }
            $changed = true;
        }
    }
    if ($changed) {
        $_SESSION['stavo_mfa_reauth_required'] = true;
        session_regenerate_id(true);
    }
}

function stavoAuthAttemptScopes(PDO $db, string $username): array
{
    $stmt = $db->prepare("SELECT `meta_value` FROM `stavo_meta` WHERE `meta_key` = 'auth_rate_limit_salt' LIMIT 1");
    $stmt->execute();
    $salt = $stmt->fetchColumn();
    if (!is_string($salt) || strlen($salt) < 32) {
        $candidate = bin2hex(random_bytes(32));
        $saveStmt = $db->prepare(
            "INSERT IGNORE INTO `stavo_meta` (`meta_key`, `meta_value`) VALUES ('auth_rate_limit_salt', :salt)"
        );
        $saveStmt->execute([':salt' => $candidate]);
        $stmt->execute();
        $salt = $stmt->fetchColumn();
    }
    if (!is_string($salt) || strlen($salt) < 32) {
        throw new RuntimeException('Der Anmeldeschutz konnte nicht initialisiert werden.');
    }

    $address = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (getenv('STAVO_TRUST_PROXY_HEADERS') === '1') {
        $forwarded = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''), 2)[0]);
        if (filter_var($forwarded, FILTER_VALIDATE_IP) !== false) {
            $address = $forwarded;
        }
    }
    $address = filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : 'unknown';
    $data = ['account:' . strtolower(trim($username)), 'address:' . $address];
    return array_values(array_unique(array_map(
        static fn(string $scope): string => hash_hmac('sha256', $scope, $salt),
        $data
    )));
}

function stavoLoginIsRateLimited(PDO $db, string $username): bool
{
    $db->exec("DELETE FROM `stavo_auth_attempts` WHERE `updated_at` < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 2 DAY)");
    $blocked = stavoLoginRateLimitRemainingSeconds($db, $username) > 0;
    if ($blocked) {
        $_SESSION['stavo_login_rate_limited'] = true;
    }
    return $blocked;
}

function stavoLoginRateLimitRemainingSeconds(PDO $db, string $username): int
{
    $scopes = stavoAuthAttemptScopes($db, $username);
    $stmt = $db->prepare(
        "SELECT COALESCE(MAX(TIMESTAMPDIFF(SECOND, CURRENT_TIMESTAMP, `blocked_until`)), 0)
         FROM `stavo_auth_attempts`
         WHERE `scope_hash` IN (:account_scope, :address_scope)
           AND `blocked_until` > CURRENT_TIMESTAMP"
    );
    $stmt->execute([
        ':account_scope' => $scopes[0],
        ':address_scope' => $scopes[1],
    ]);
    return max(0, (int) $stmt->fetchColumn());
}

function stavoFormatLoginRateLimitWait(int $remainingSeconds): string
{
    if ($remainingSeconds <= 0) {
        return 'jetzt';
    }

    $minutes = max(1, (int) ceil($remainingSeconds / 60));
    return $minutes . ' ' . ($minutes === 1 ? 'Minute' : 'Minuten');
}

function stavoLoginRateLimitMessage(PDO $db, string $username): string
{
    $remainingSeconds = stavoLoginRateLimitRemainingSeconds($db, $username);
    if ($remainingSeconds === 0) {
        return 'Zu viele Anmeldeversuche. Bitte versuche es erneut.';
    }
    return 'Zu viele Anmeldeversuche. Bitte warte '
        . stavoFormatLoginRateLimitWait($remainingSeconds)
        . ' und versuche es erneut.';
}

function stavoRecordFailedLogin(PDO $db, string $username, bool $includeAccount = true): void
{
    $scopes = stavoAuthAttemptScopes($db, $username);
    $scopeConfig = [
        0 => $includeAccount ? ['threshold' => 5, 'account' => true] : null,
        1 => ['threshold' => 20, 'account' => false],
    ];
    foreach ($scopeConfig as $scopeIndex => $config) {
        if ($config === null) {
            continue;
        }
        $scope = $scopes[$scopeIndex];
        $stmt = $db->prepare(
            "INSERT INTO `stavo_auth_attempts` (`scope_hash`, `failed_attempts`, `window_started_at`)
             VALUES (:scope, 1, CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE
              `failed_attempts` = CASE
                WHEN `window_started_at` < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE) THEN 1
                ELSE `failed_attempts` + 1
              END,
              `window_started_at` = CASE
                WHEN `window_started_at` < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE) THEN CURRENT_TIMESTAMP
                ELSE `window_started_at`
              END"
        );
        $stmt->execute([':scope' => $scope]);

        $read = $db->prepare(
            "SELECT `failed_attempts`, `window_started_at`
             FROM `stavo_auth_attempts` WHERE `scope_hash` = :scope LIMIT 1"
        );
        $read->execute([':scope' => $scope]);
        $row = $read->fetch();
        $attempts = (int) ($row['failed_attempts'] ?? 0);
        $withinWindow = is_array($row)
            && strtotime((string) $row['window_started_at']) >= time() - 900;
        if ($withinWindow && $attempts >= $config['threshold']) {
            $seconds = $config['account']
                ? min(3600, 60 * (2 ** min(6, $attempts - $config['threshold'])))
                : 900;
            $block = $db->prepare(
                "UPDATE `stavo_auth_attempts`
                 SET `blocked_until` = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL :seconds SECOND)
                 WHERE `scope_hash` = :scope"
            );
            $block->execute([':seconds' => $seconds, ':scope' => $scope]);
        }
    }
}

function stavoClearLoginFailures(PDO $db, string $username): void
{
    $stmt = $db->prepare("DELETE FROM `stavo_auth_attempts` WHERE `scope_hash` = :scope");
    $scopes = stavoAuthAttemptScopes($db, $username);
    $stmt->execute([':scope' => $scopes[0]]);
}

function stavoConsumeRateLimitNotice(): bool
{
    $blocked = !empty($_SESSION['stavo_login_rate_limited']);
    unset($_SESSION['stavo_login_rate_limited']);
    return $blocked;
}

function stavoCompleteMfaLogin(PDO $db, string $username, string $context): void
{
    $stmt = $db->prepare(
        "SELECT `role`, `password_session_generation` FROM `stavo_users`
         WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1"
    );
    $stmt->execute([':username' => strtolower($username)]);
    $account = $stmt->fetch();
    $role = strtolower((string) ($account['role'] ?? ''));
    if ($role === '' || !in_array($context, ['admin', 'teacher', 'hub', 'student_parent'], true)) {
        throw new RuntimeException('Das Konto ist nicht mehr aktiv oder die MFA-Anmeldung ist ungültig.');
    }

    session_regenerate_id(true);
    if ($context === 'admin') {
        $_SESSION['stavo_db_user'] = $username;
    } elseif ($context === 'teacher') {
        $_SESSION['stavo_teacher_user'] = $username;
        $_SESSION['stavo_teacher_role'] = $role;
    } elseif ($context === 'hub') {
        $_SESSION['stavo_hub_user'] = $username;
        $_SESSION['stavo_hub_role'] = $role;
    } else {
        $_SESSION['stavo_sp_user'] = $username;
        $_SESSION['stavo_sp_role'] = $role;
    }
    if (!is_array($_SESSION['stavo_mfa_authenticated_users'] ?? null)) {
        $_SESSION['stavo_mfa_authenticated_users'] = [];
    }
    $_SESSION['stavo_mfa_authenticated_users'][strtolower($username)] = true;
    stavoSyncSessionPasswordGeneration($db, $username);
    unset(
        $_SESSION['stavo_mfa_pending_user'],
        $_SESSION['stavo_mfa_pending_context'],
        $_SESSION['stavo_mfa_pending_started_at'],
        $_SESSION['stavo_mfa_enrollment_allowed'],
        $_SESSION['stavo_mfa_pending_secret'],
        $_SESSION['stavo_mfa_csrf'],
        $_SESSION['stavo_mfa_enrolled_user'],
        $_SESSION['stavo_mfa_recovery_codes']
    );
    stavoMarkAuthenticatedSession();
    stavoClearLoginFailures($db, strtolower($username));
    stavoWriteAuditLog($db, $username, 'auth.mfa_login', 'session', $username, 'MFA erfolgreich');
    $destination = [
        'admin' => 'admin.php',
        'teacher' => 'teachers.php',
        'hub' => 'stavo_hub.php',
        'student_parent' => 'student_parent.php',
    ][$context];
    header('Location: ' . $destination);
    exit;
}
