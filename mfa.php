<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
require_once __DIR__ . '/qr_code.php';
stavoStartSession();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

$db = stavoDb();
$contexts = [
    'admin' => 'admin.php',
    'teacher' => 'teachers.php',
    'hub' => 'stavo_hub.php',
    'student_parent' => 'student_parent.php',
];
$username = $_SESSION['stavo_mfa_pending_user'] ?? null;
$context = $_SESSION['stavo_mfa_pending_context'] ?? null;
$startedAt = (int) ($_SESSION['stavo_mfa_pending_started_at'] ?? 0);
if (
    !is_string($username) || $username === ''
    || !is_string($context) || !isset($contexts[$context])
    || $startedAt < 1
) {
    http_response_code(403);
    exit('Keine aktive MFA-Anmeldung.');
}
if (time() - $startedAt > 300) {
    unset(
        $_SESSION['stavo_mfa_pending_user'],
        $_SESSION['stavo_mfa_pending_context'],
        $_SESSION['stavo_mfa_pending_started_at'],
        $_SESSION['stavo_mfa_enrollment_allowed'],
        $_SESSION['stavo_mfa_pending_secret'],
        $_SESSION['stavo_mfa_csrf']
    );
    header('Location: ' . $contexts[$context] . '?mfa=expired');
    exit;
}

$accountStmt = $db->prepare(
    "SELECT `id`, `role`, `mfa_secret_enc`, `mfa_recovery_hashes`, `mfa_last_counter`
     FROM `stavo_users` WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1"
);
$accountStmt->execute([':username' => strtolower($username)]);
$account = $accountStmt->fetch();
if (!$account) {
    http_response_code(403);
    exit('Das Konto ist nicht für diese MFA-Anmeldung zugelassen.');
}
$enrollmentAllowed = !empty($_SESSION['stavo_mfa_enrollment_allowed'])
    && strtolower((string) ($_SESSION['stavo_mfa_pending_user'] ?? '')) === strtolower($username)
    && empty($account['mfa_secret_enc']);
if (!stavoUserRequiresMfa($db, $username) && !$enrollmentAllowed) {
    http_response_code(403);
    exit('Für dieses Konto wurde keine MFA-Anmeldung oder optionale Einrichtung gestartet.');
}

$errors = [];
$enrolled = ($_GET['enrolled'] ?? '') === '1';
$mfaConfigured = true;
try {
    if (stavoEnsureAppEncryptionKey($db)) {
        unset($_SESSION['stavo_mfa_pending_secret']);
    }
    stavoAppEncryptionKey();
} catch (RuntimeException $exception) {
    $mfaConfigured = false;
    $errors[] = $exception->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!stavoMfaVerifyCsrf()) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } elseif (stavoLoginIsRateLimited($db, $username)) {
        $errors[] = 'Zu viele Anmeldeversuche. Bitte warte 15 Minuten und starte die Anmeldung erneut.';
    } elseif (!$mfaConfigured) {
        $errors[] = 'MFA ist ohne den STAVO_APP_KEY nicht verfügbar.';
    } elseif (($_POST['action'] ?? '') === 'finish_enrollment' && $enrolled) {
        if (
            ($_SESSION['stavo_mfa_enrolled_user'] ?? null) !== strtolower($username)
            || !is_array($_SESSION['stavo_mfa_recovery_codes'] ?? null)
        ) {
            $errors[] = 'Die Wiederherstellungscodes sind nicht mehr verfügbar. Anmeldung erneut starten.';
        } else {
            unset($_SESSION['stavo_mfa_enrolled_user'], $_SESSION['stavo_mfa_recovery_codes']);
            stavoCompleteMfaLogin($db, strtolower($username), $context);
        }
    } elseif (($_POST['action'] ?? '') === 'enroll' && empty($account['mfa_secret_enc'])) {
        $secret = $_SESSION['stavo_mfa_pending_secret'] ?? null;
        $code = trim((string) ($_POST['code'] ?? ''));
        $counter = is_string($secret) ? stavoTotpMatchedCounter($secret, $code) : null;
        if (!is_string($secret) || $counter === null) {
            stavoRecordFailedLogin($db, $username);
            $errors[] = stavoLoginIsRateLimited($db, $username)
                ? 'Zu viele Anmeldeversuche. Bitte warte 15 Minuten und starte die Anmeldung erneut.'
                : 'Der Einmalcode ist ungültig. Prüfe die Uhrzeit des Geräts und versuche es erneut.';
        } else {
            $recovery = stavoGenerateRecoveryCodes();
            $encryptedSecret = stavoEncryptMfaSecret($secret);
            $recoveryJson = json_encode($recovery['hashes'], JSON_UNESCAPED_SLASHES);
            if (!is_string($recoveryJson)) {
                throw new RuntimeException('Wiederherstellungscodes konnten nicht gespeichert werden.');
            }
            $saveStmt = $db->prepare(
                "UPDATE `stavo_users`
                 SET `mfa_secret_enc` = :secret, `mfa_recovery_hashes` = :recovery, `mfa_last_counter` = :counter
                 WHERE `id` = :id AND `active` = 1 AND `mfa_secret_enc` IS NULL"
            );
            $saveStmt->execute([
                ':secret' => $encryptedSecret,
                ':recovery' => $recoveryJson,
                ':counter' => $counter,
                ':id' => (int) $account['id'],
            ]);
            if ($saveStmt->rowCount() !== 1) {
                $errors[] = 'MFA konnte nicht aktiviert werden. Bitte Anmeldung erneut starten.';
            } else {
                $_SESSION['stavo_mfa_recovery_codes'] = $recovery['codes'];
                $_SESSION['stavo_mfa_enrolled_user'] = strtolower($username);
                header('Location: mfa.php?enrolled=1');
                exit;
            }
        }
    } elseif (($_POST['action'] ?? '') === 'verify' && !empty($account['mfa_secret_enc'])) {
        $secret = stavoDecryptMfaSecret((string) $account['mfa_secret_enc']);
        $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
        if ($secret === null) {
            $errors[] = 'Der MFA-Schlüssel kann nicht entschlüsselt werden. Prüfe STAVO_APP_KEY.';
        } else {
            $counter = stavoTotpMatchedCounter($secret, $code);
            if ($counter !== null && $counter > (int) $account['mfa_last_counter']) {
                $updateCounter = $db->prepare(
                    "UPDATE `stavo_users` SET `mfa_last_counter` = :counter
                     WHERE `id` = :id AND `mfa_last_counter` < :counter AND `active` = 1"
                );
                $updateCounter->execute([':counter' => $counter, ':id' => (int) $account['id']]);
                if ($updateCounter->rowCount() === 1) {
                    stavoCompleteMfaLogin($db, strtolower($username), $context);
                }
            }

            $recoveryHashes = json_decode((string) ($account['mfa_recovery_hashes'] ?? ''), true);
            if (is_array($recoveryHashes)) {
                foreach ($recoveryHashes as $index => $hash) {
                    if (is_string($hash) && password_verify($code, $hash)) {
                        array_splice($recoveryHashes, (int) $index, 1);
                        $updatedHashes = json_encode(array_values($recoveryHashes), JSON_UNESCAPED_SLASHES);
                        $recoveryUpdate = $db->prepare(
                            "UPDATE `stavo_users` SET `mfa_recovery_hashes` = :hashes
                             WHERE `id` = :id AND `mfa_recovery_hashes` = :previous AND `active` = 1"
                        );
                        $recoveryUpdate->execute([
                            ':hashes' => is_string($updatedHashes) ? $updatedHashes : '[]',
                            ':id' => (int) $account['id'],
                            ':previous' => (string) $account['mfa_recovery_hashes'],
                        ]);
                        if ($recoveryUpdate->rowCount() === 1) {
                            stavoCompleteMfaLogin($db, strtolower($username), $context);
                        }
                        break;
                    }
                }
            }
            stavoRecordFailedLogin($db, $username);
            $errors[] = stavoLoginIsRateLimited($db, $username)
                ? 'Zu viele Anmeldeversuche. Bitte warte 15 Minuten und starte die Anmeldung erneut.'
                : 'Der Einmal- oder Wiederherstellungscode ist ungültig oder wurde bereits verwendet.';
        }
    } else {
        $errors[] = 'Ungültige MFA-Aktion.';
    }
}

$enrollmentSecret = null;
$provisioningUri = '';
$qrSvg = '';
$qrError = '';
if (empty($account['mfa_secret_enc'])) {
    $enrollmentSecret = stavoPendingMfaEnrollmentSecret($mfaConfigured);
    if ($enrollmentSecret !== null) {
        $label = rawurlencode('STAVO:' . strtolower($username));
        $provisioningUri = 'otpauth://totp/' . $label . '?secret=' . $enrollmentSecret
            . '&issuer=STAVO&algorithm=SHA1&digits=6&period=30';
        try {
            $qrSvg = stavoQrCodeSvg($provisioningUri);
        } catch (LengthException $exception) {
            $qrError = 'Die Einrichtungscode-Adresse ist zu lang. Verwende den manuellen Schlüssel.';
        }
    }
}
$csrfToken = stavoMfaCsrfToken();
$recoveryCodes = $enrolled && is_array($_SESSION['stavo_mfa_recovery_codes'] ?? null)
    ? $_SESSION['stavo_mfa_recovery_codes']
    : [];
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>STAVO – Mehr-Faktor-Anmeldung</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<main class="container" style="max-width:620px; margin:48px auto;">
  <section class="surface">
    <?php if (empty($account['mfa_secret_enc'])): ?>
      <p class="tag">Optionale Kontosicherheit · MFA einrichten</p>
    <?php elseif ($enrolled): ?>
      <p class="tag">MFA aktiviert · Wiederherstellungscodes</p>
    <?php endif; ?>
    <h1 style="margin-top:0;">Mehr-Faktor-Anmeldung</h1>
    <p>Kontoinhaber: <strong><?= htmlspecialchars(strtolower($username), ENT_QUOTES, 'UTF-8') ?></strong></p>
    <?php foreach ($errors as $error): ?>
      <p role="alert" style="color:#8f1831;"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
    <?php endforeach; ?>
    <?php if ($enrolled && $recoveryCodes !== []): ?>
      <h2>Wiederherstellungscodes – jetzt sicher speichern</h2>
      <p>Jeder Code ist einmalig. Die Codes werden danach nicht erneut angezeigt.</p>
      <ul><?php foreach ($recoveryCodes as $code): ?><li><code><?= htmlspecialchars((string) $code, ENT_QUOTES, 'UTF-8') ?></code></li><?php endforeach; ?></ul>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="finish_enrollment">
        <button class="btn" type="submit">Codes gespeichert – weiter</button>
      </form>
    <?php elseif (empty($account['mfa_secret_enc'])): ?>
      <h2>MFA jetzt einrichten</h2>
      <?php if (!$mfaConfigured): ?>
        <p>Die MFA-Einrichtung ist gesperrt, bis ein gültiger Schlüssel verfügbar ist. Bei einer Neuinstallation wird er automatisch geschützt gespeichert; bei bereits eingerichteten MFA-Konten muss der ursprüngliche Schlüssel wiederhergestellt werden. Bis dahin wird kein Einrichtungs-Schlüssel angezeigt.</p>
      <?php else: ?>
        <p>Füge dieses Konto in einer TOTP-kompatiblen Authenticator-App hinzu. Der Server erzeugt den QR-Code lokal. Alternativ kannst du den manuellen Schlüssel verwenden.</p>
        <?php if ($qrSvg !== ''): ?>
          <div style="max-width:280px;" aria-label="QR-Code für die Authenticator-App"><?= $qrSvg ?></div>
        <?php elseif ($qrError !== ''): ?>
          <p role="status"><?= htmlspecialchars($qrError, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <p><strong>Manueller Schlüssel:</strong> <code><?= htmlspecialchars((string) $enrollmentSecret, ENT_QUOTES, 'UTF-8') ?></code></p>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="action" value="enroll">
          <label for="code">Sechsstelliger Code</label>
          <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
          <button class="btn" type="submit">MFA aktivieren</button>
        </form>
      <?php endif; ?>
    <?php elseif (!$mfaConfigured): ?>
      <p role="alert">Die Anmeldung ist gesperrt, bis der ursprüngliche STAVO_APP_KEY wiederhergestellt wurde. Ein neuer Schlüssel könnte vorhandene MFA-Geheimnisse unbrauchbar machen.</p>
    <?php else: ?>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="verify">
        <label for="code">Authenticator-Code oder Wiederherstellungscode</label>
        <input id="code" name="code" autocomplete="one-time-code" required autofocus>
        <button class="btn" type="submit">Anmelden</button>
      </form>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
