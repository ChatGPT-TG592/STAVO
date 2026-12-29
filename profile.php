<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();

if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

function profileEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function profileCsrfToken(): string
{
    if (empty($_SESSION['profile_csrf'])) {
        $_SESSION['profile_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['profile_csrf'];
}

function profileVerifyCsrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(profileCsrfToken(), $token);
}

function profileValidDate(string $date): bool
{
    if ($date === '') {
        return true;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
        return false;
    }
    [$year, $month, $day] = array_map('intval', explode('-', $date));
    return checkdate($month, $day, $year);
}

function profileSanitizePhotoData(string $tmpName, string $mime): array
{
    $sanitized = stavoReencodeUploadedPhoto($tmpName, $mime);
    return [
        'mime' => (string) $sanitized['mime'],
        'data' => (string) $sanitized['data'],
        'sha256' => hash('sha256', (string) $sanitized['data']),
    ];
}

$db = stavoDb();
$errors = [];
$notices = [];
$portal = is_string($_GET['portal'] ?? null) ? $_GET['portal'] : '';
$sessionUsers = [
    'student_parent' => $_SESSION['stavo_sp_user'] ?? null,
    'teacher' => $_SESSION['stavo_teacher_user'] ?? null,
    'admin' => $_SESSION['stavo_db_user'] ?? null,
];
$requestedPortal = $portal;
if (!in_array($portal, array_keys($sessionUsers), true)) {
    $portal = '';
    foreach (['student_parent', 'teacher', 'admin'] as $candidatePortal) {
        if (is_string($sessionUsers[$candidatePortal]) && $sessionUsers[$candidatePortal] !== '') {
            $portal = $candidatePortal;
            break;
        }
    }
}
$currentUser = $portal !== '' && is_string($sessionUsers[$portal] ?? null)
    ? strtolower(trim($sessionUsers[$portal]))
    : '';
if (in_array($requestedPortal, array_keys($sessionUsers), true) && !is_string($sessionUsers[$requestedPortal] ?? null)) {
    $currentUser = '';
}
$accountStmt = $db->prepare(
    "SELECT `role` FROM `stavo_users` WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1"
);
$accountStmt->execute([':username' => $currentUser]);
$currentRole = strtolower((string) ($accountStmt->fetchColumn() ?? ''));
if ($currentUser === '' || $currentRole === '') {
    http_response_code(403);
    exit('Bitte melde dich mit deinem STAVO-Konto an.');
}
$mfaEnabled = stavoUserRequiresMfa($db, $currentUser);

$canManageIdentity = stavoHasPermission($db, $currentUser, 'identity.manage');
$status = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
if ($status === 'profile_saved') {
    $notices[] = 'Deine Profilangaben wurden gespeichert.';
} elseif ($status === 'person_saved') {
    $notices[] = 'Das Schulprofil wurde gespeichert.';
} elseif ($status === 'card_issued') {
    $notices[] = 'Der Ausweis wurde für das aktuelle Schuljahr ausgestellt.';
} elseif ($status === 'bulk_cards_issued') {
    $issuedCount = filter_var($_GET['count'] ?? null, FILTER_VALIDATE_INT);
    $notices[] = max(0, (int) $issuedCount) . ' Schülerausweise wurden für das aktuelle Schuljahr ausgestellt bzw. erneuert.';
} elseif ($status === 'document_issued') {
    $notices[] = 'Die Bescheinigung wurde ausgestellt.';
} elseif ($status === 'revoked') {
    $notices[] = 'Die Ausstellung wurde widerrufen.';
} elseif ($status === 'password_changed') {
    $notices[] = 'Das Passwort wurde geändert. Bitte melde dich erneut an.';
} elseif ($status === 'mfa_reset') {
    $notices[] = 'MFA wurde zurückgesetzt. Du kannst sie bei Bedarf erneut einrichten.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!profileVerifyCsrf()) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte lade die Seite neu.';
    } elseif ($action === 'enable_mfa') {
        $context = match ($portal) {
            'admin' => 'admin',
            'teacher' => 'teacher',
            'student_parent' => 'student_parent',
            default => null,
        };
        if ($context === null) {
            $errors[] = 'MFA kann aus diesem Bereich nicht eingerichtet werden.';
        } elseif (stavoUserRequiresMfa($db, $currentUser)) {
            $notices[] = 'MFA ist für dieses Konto bereits aktiviert.';
        } else {
            stavoBeginMfaChallenge($currentUser, $context, true);
            header('Location: mfa.php', true, 303);
            exit;
        }
    } elseif ($action === 'reset_own_mfa') {
        $password = (string) ($_POST['current_password'] ?? '');
        if (!$mfaEnabled) {
            $errors[] = 'Für dieses Konto ist keine MFA eingerichtet.';
        } elseif (!verifyDbCredentials($currentUser, $password)) {
            $errors[] = 'Das Passwort ist ungültig; MFA wurde nicht zurückgesetzt.';
        } else {
            $resetMfa = $db->prepare(
                "UPDATE `stavo_users`
                 SET `mfa_secret_enc` = NULL, `mfa_recovery_hashes` = NULL, `mfa_last_counter` = 0
                 WHERE LOWER(`username`) = :username AND `active` = 1 AND `mfa_secret_enc` IS NOT NULL"
            );
            $resetMfa->execute([':username' => $currentUser]);
            if ($resetMfa->rowCount() !== 1) {
                $errors[] = 'MFA wurde zwischenzeitlich geändert. Bitte lade die Seite neu.';
            } else {
                stavoWriteAuditLog($db, $currentUser, 'user.mfa_reset_self', 'user', $currentUser, 'MFA und Wiederherstellungscodes selbst zurückgesetzt');
                header('Location: profile.php?portal=' . rawurlencode($portal) . '&status=mfa_reset', true, 303);
                exit;
            }
        }
    } elseif ($action === 'change_own_password') {
            $oldPassword = (string) ($_POST['old_password'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $newPasswordConfirm = (string) ($_POST['new_password_confirm'] ?? '');
            $stmt = $db->prepare("SELECT `password_hash` FROM `stavo_users` WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1");
            $stmt->execute([':username' => $currentUser]);
            $hash = $stmt->fetchColumn();
            if (!is_string($hash) || !password_verify($oldPassword, $hash)) {
                $errors[] = 'Das alte Passwort ist ungültig.';
            } elseif (mb_strlen($newPassword, 'UTF-8') < 12 || $newPassword !== $newPasswordConfirm) {
                $errors[] = 'Das neue Passwort muss mindestens 12 Zeichen lang sein und identisch wiederholt werden.';
            } else {
                $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                $db->prepare("UPDATE `stavo_users` SET `password_hash` = :hash WHERE LOWER(`username`) = :username")
                    ->execute([':hash' => $newHash, ':username' => $currentUser]);
                stavoInvalidateUserSessions($db, $currentUser);
                stavoWriteAuditLog($db, $currentUser, 'user.password_change', 'user', $currentUser, 'Passwort selbst geändert');
                $_SESSION = [];
                if (ini_get('session.use_cookies')) {
                    $params = session_get_cookie_params();
                    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
                }
                session_destroy();
                header('Location: profile.php?status=password_changed');
                exit;
            }
    } elseif ($action === 'save_own_profile') {
        $email = is_string($_POST['school_email'] ?? null) ? trim($_POST['school_email']) : '';
        $phone = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
        if (
            ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email, 'UTF-8') > 254))
            || mb_strlen($phone, 'UTF-8') > 40
        ) {
            $errors[] = 'Bitte eine gültige Schul-E-Mail-Adresse und eine Telefonnummer mit höchstens 40 Zeichen angeben.';
        } else {
            $duplicateEmailStmt = $db->prepare(
                "SELECT 1 FROM `stavo_user_profiles`
                 WHERE LOWER(`school_email`) = LOWER(:email) AND LOWER(`username`) != :username
                   AND `school_email` != ''
                 LIMIT 1"
            );
            $duplicateEmailStmt->execute([':email' => $email, ':username' => $currentUser]);
            if ($email !== '' && $duplicateEmailStmt->fetchColumn()) {
                $errors[] = 'Diese Schul-E-Mail-Adresse ist bereits einem anderen Profil zugeordnet.';
            } else {
                $db->prepare(
                    "INSERT INTO `stavo_user_profiles` (`username`, `school_email`, `phone`)
                     VALUES (:username, :school_email, :phone)
                     ON DUPLICATE KEY UPDATE `school_email` = VALUES(`school_email`), `phone` = VALUES(`phone`)"
                )->execute([
                    ':username' => $currentUser,
                    ':school_email' => $email,
                    ':phone' => $phone,
                ]);
                stavoWriteAuditLog($db, $currentUser, 'profile.self_update', 'user_profile', $currentUser, 'Kontaktangaben aktualisiert');
                header('Location: profile.php?portal=' . rawurlencode($portal) . '&status=profile_saved');
                exit;
            }
        }
    } elseif ($action === 'admin_save_profile') {
        if (!$canManageIdentity) {
            $errors[] = 'Keine Berechtigung zur Pflege geschützter Profilangaben.';
        } else {
            $targetUser = is_string($_POST['target_username'] ?? null) ? strtolower(trim($_POST['target_username'])) : '';
            $firstName = is_string($_POST['first_name'] ?? null) ? trim($_POST['first_name']) : '';
            $lastName = is_string($_POST['last_name'] ?? null) ? trim($_POST['last_name']) : '';
            $email = is_string($_POST['school_email'] ?? null) ? trim($_POST['school_email']) : '';
            $phone = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
            $birthDate = is_string($_POST['birth_date'] ?? null) ? trim($_POST['birth_date']) : '';
            $removePhoto = ($_POST['remove_photo'] ?? '') === '1';
            $targetStmt = $db->prepare(
                "SELECT `role` FROM `stavo_users` WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1"
            );
            $targetStmt->execute([':username' => $targetUser]);
            $targetRole = strtolower((string) ($targetStmt->fetchColumn() ?? ''));
            $validPerson = $targetRole !== ''
                && $firstName !== ''
                && $lastName !== ''
                && mb_strlen($firstName, 'UTF-8') <= 80
                && mb_strlen($lastName, 'UTF-8') <= 80
                && ($email === '' || (filter_var($email, FILTER_VALIDATE_EMAIL) && mb_strlen($email, 'UTF-8') <= 254))
                && mb_strlen($phone, 'UTF-8') <= 40
                && profileValidDate($birthDate);
            $photo = null;
            $photoFile = $_FILES['profile_photo'] ?? null;
            $uploadError = is_array($photoFile) ? (int) ($photoFile['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
            if ($uploadError !== UPLOAD_ERR_NO_FILE && $uploadError !== UPLOAD_ERR_OK) {
                $errors[] = 'Das Profilfoto konnte nicht hochgeladen werden. Bitte prüfe die Dateigröße und versuche es erneut.';
            } elseif ($uploadError === UPLOAD_ERR_OK) {
                $tmpName = is_array($photoFile) && is_string($photoFile['tmp_name'] ?? null) ? $photoFile['tmp_name'] : '';
                $fileSize = is_array($photoFile) ? (int) ($photoFile['size'] ?? 0) : 0;
                $imageInfo = $tmpName !== '' && $fileSize > 0 && $fileSize <= 5 * 1024 * 1024 && is_uploaded_file($tmpName)
                    ? @getimagesize($tmpName)
                    : false;
                $finfo = class_exists('finfo') ? new finfo(FILEINFO_MIME_TYPE) : null;
                $mime = $finfo instanceof finfo && $tmpName !== '' ? $finfo->file($tmpName) : false;
                if (
                    !is_array($imageInfo) || !is_string($mime)
                    || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
                    || (int) ($imageInfo[0] ?? 0) > 8000 || (int) ($imageInfo[1] ?? 0) > 8000
                    || (int) ($imageInfo[0] ?? 0) * (int) ($imageInfo[1] ?? 0) > 32000000
                ) {
                    $errors[] = 'Das Profilfoto muss ein gültiges JPEG-, PNG- oder WebP-Bild mit höchstens 5 MB sein.';
                } else {
                    try {
                        $photo = stavoReencodeUploadedPhoto($tmpName, $mime);
                    } catch (Throwable $exception) {
                        $errors[] = $exception->getMessage();
                    }
                }
            }

            if (!$validPerson) {
                $errors[] = 'Bitte prüfe Konto, Vor- und Nachnamen, Schul-E-Mail, Telefonnummer und Geburtsdatum.';
            }
            $duplicateEmailStmt = $db->prepare(
                "SELECT 1 FROM `stavo_user_profiles`
                 WHERE LOWER(`school_email`) = LOWER(:email) AND LOWER(`username`) != :username
                   AND `school_email` != ''
                 LIMIT 1"
            );
            $duplicateEmailStmt->execute([':email' => $email, ':username' => $targetUser]);
            if ($email !== '' && $duplicateEmailStmt->fetchColumn()) {
                $errors[] = 'Diese Schul-E-Mail-Adresse ist bereits einem anderen Profil zugeordnet.';
            }

            if ($errors === []) {
                $studentStmt = $db->prepare(
                    "SELECT `id` FROM `stavo_students` WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1"
                );
                $studentStmt->execute([':username' => $targetUser]);
                $studentId = $studentStmt->fetchColumn();
                $db->beginTransaction();
                if ($studentId !== false && $studentId !== null && (string) $studentId !== '') {
                    $db->prepare(
                        "UPDATE `stavo_students`
                         SET `first_name` = :first_name, `last_name` = :last_name, `display_name` = :display_name
                         WHERE `id` = :student_id"
                    )->execute([
                        ':first_name' => $firstName,
                        ':last_name' => $lastName,
                        ':display_name' => trim($firstName . ' ' . $lastName),
                        ':student_id' => $studentId,
                    ]);
                }
                if ($photo !== null) {
                    $profileStmt = $db->prepare(
                        "INSERT INTO `stavo_user_profiles`
                         (`username`, `school_email`, `phone`, `first_name`, `last_name`, `birth_date`, `photo_mime`, `photo_data`, `photo_sha256`)
                         VALUES (:username, :school_email, :phone, :first_name, :last_name, :birth_date, :photo_mime, :photo_data, :photo_sha256)
                         ON DUPLICATE KEY UPDATE `school_email` = VALUES(`school_email`), `phone` = VALUES(`phone`),
                          `first_name` = VALUES(`first_name`), `last_name` = VALUES(`last_name`), `birth_date` = VALUES(`birth_date`),
                          `photo_mime` = VALUES(`photo_mime`), `photo_data` = VALUES(`photo_data`), `photo_sha256` = VALUES(`photo_sha256`)"
                    );
                    $profileStmt->bindValue(':username', $targetUser);
                    $profileStmt->bindValue(':school_email', $email);
                    $profileStmt->bindValue(':phone', $phone);
                    $profileStmt->bindValue(':first_name', $firstName);
                    $profileStmt->bindValue(':last_name', $lastName);
                    $profileStmt->bindValue(':birth_date', $birthDate !== '' ? $birthDate : null);
                    $profileStmt->bindValue(':photo_mime', $photo['mime']);
                    $profileStmt->bindValue(':photo_data', $photo['data'], PDO::PARAM_LOB);
                    $profileStmt->bindValue(':photo_sha256', $photo['sha256']);
                    $profileStmt->execute();
                } else {
                    $profileStmt = $db->prepare(
                        "INSERT INTO `stavo_user_profiles`
                         (`username`, `school_email`, `phone`, `first_name`, `last_name`, `birth_date`)
                         VALUES (:username, :school_email, :phone, :first_name, :last_name, :birth_date)
                         ON DUPLICATE KEY UPDATE `school_email` = VALUES(`school_email`), `phone` = VALUES(`phone`),
                          `first_name` = VALUES(`first_name`), `last_name` = VALUES(`last_name`), `birth_date` = VALUES(`birth_date`)"
                    );
                    if ($removePhoto) {
                        $profileStmt = $db->prepare(
                            "INSERT INTO `stavo_user_profiles`
                             (`username`, `school_email`, `phone`, `first_name`, `last_name`, `birth_date`, `photo_mime`, `photo_data`, `photo_sha256`)
                             VALUES (:username, :school_email, :phone, :first_name, :last_name, :birth_date, '', NULL, '')
                             ON DUPLICATE KEY UPDATE `school_email` = VALUES(`school_email`), `phone` = VALUES(`phone`),
                              `first_name` = VALUES(`first_name`), `last_name` = VALUES(`last_name`), `birth_date` = VALUES(`birth_date`),
                              `photo_mime` = '', `photo_data` = NULL, `photo_sha256` = ''"
                        );
                    }
                    $profileStmt->execute([
                        ':username' => $targetUser,
                        ':school_email' => $email,
                        ':phone' => $phone,
                        ':first_name' => $firstName,
                        ':last_name' => $lastName,
                        ':birth_date' => $birthDate !== '' ? $birthDate : null,
                    ]);
                }
                $db->commit();
                stavoWriteAuditLog($db, $currentUser, 'identity.profile.update', 'user_profile', $targetUser, 'Geschützte Angaben aktualisiert');
                header('Location: profile.php?portal=' . rawurlencode($portal) . '&manage=1&status=person_saved');
                exit;
            }
        }
    } elseif ($action === 'issue_card' || $action === 'issue_cards_bulk') {
        if (!$canManageIdentity) {
            $errors[] = 'Keine Berechtigung zum Ausstellen von Schulausweisen.';
        } else {
            $isBulkIssue = $action === 'issue_cards_bulk';
            $rawTargets = $isBulkIssue ? ($_POST['target_usernames'] ?? null) : [$_POST['target_username'] ?? null];
            $targetUsers = [];
            if (!is_array($rawTargets)) {
                $errors[] = 'Bitte wähle mindestens eine gültige Person aus.';
            } else {
                foreach ($rawTargets as $rawTarget) {
                    if (!is_string($rawTarget)) {
                        $errors[] = 'Die Auswahlliste enthält einen ungültigen Eintrag.';
                        break;
                    }
                    $targetUser = strtolower(trim($rawTarget));
                    if (preg_match('/^[a-z0-9_.-]{2,64}$/', $targetUser) !== 1) {
                        $errors[] = 'Die Auswahlliste enthält einen ungültigen Benutzernamen.';
                        break;
                    }
                    $targetUsers[$targetUser] = $targetUser;
                }
                $targetUsers = array_values($targetUsers);
                if ($targetUsers === []) {
                    $errors[] = 'Bitte wähle mindestens eine gültige Person aus.';
                }
            }

            if ($errors === []) {
                $placeholders = [];
                $queryParams = [];
                foreach ($targetUsers as $index => $targetUser) {
                    $placeholder = ':target_' . $index;
                    $placeholders[] = $placeholder;
                    $queryParams[$placeholder] = $targetUser;
                }
                $issueStmt = $db->prepare(
                    "SELECT u.`username`, u.`role`, p.`photo_mime`, p.`photo_sha256`, p.`school_email`,
                            p.`first_name`, p.`last_name`, s.`id` AS student_id, s.`display_name` AS student_name
                     FROM `stavo_users` u
                     LEFT JOIN `stavo_user_profiles` p ON LOWER(p.`username`) = LOWER(u.`username`)
                     LEFT JOIN `stavo_students` s ON LOWER(s.`username`) = LOWER(u.`username`)
                       AND s.`active` = 1 AND u.`role` = 'student'
                     WHERE LOWER(u.`username`) IN (" . implode(', ', $placeholders) . ")
                       AND u.`active` = 1
                       AND (u.`role` = 'teacher' OR (u.`role` = 'student' AND s.`id` IS NOT NULL))"
                );
                $issueStmt->execute($queryParams);
                $identities = $issueStmt->fetchAll();
                $identitiesByUsername = [];
                foreach ($identities as $identity) {
                    $identitiesByUsername[strtolower((string) $identity['username'])] = $identity;
                }
                if (count($identitiesByUsername) !== count($targetUsers)) {
                    $errors[] = 'Mindestens eine Auswahl ist kein aktives Schüler- oder Lehrkraftkonto mit zugeordnetem Schulprofil. Bitte prüfe die Auswahl und versuche es erneut.';
                }
            }

            if ($errors === []) {
                $settingsStmt = $db->prepare("SELECT `meta_value` FROM `stavo_meta` WHERE `meta_key` = 'settings' LIMIT 1");
                $settingsStmt->execute();
                $settingsRaw = json_decode((string) ($settingsStmt->fetchColumn() ?: '{}'), true);
                $schoolName = is_array($settingsRaw) ? trim((string) ($settingsRaw['school_line'] ?? '')) : '';
                $schoolAddress = is_array($settingsRaw) ? trim((string) ($settingsRaw['school_address'] ?? '')) : '';
                $principalName = is_array($settingsRaw) ? trim((string) ($settingsRaw['principal_name'] ?? '')) : '';
                $incompleteProfiles = [];
                foreach ($identitiesByUsername as $targetUser => $identity) {
                    $cardType = strtolower((string) $identity['role']) === 'student' ? 'student' : 'teacher';
                    $fullName = $cardType === 'student'
                        ? trim((string) $identity['student_name'])
                        : trim((string) ($identity['first_name'] ?? '') . ' ' . (string) ($identity['last_name'] ?? ''));
                    if (
                        $fullName === '' && $cardType === 'student'
                        && trim((string) ($identity['first_name'] ?? '') . ' ' . (string) ($identity['last_name'] ?? '')) !== ''
                    ) {
                        $fullName = trim((string) $identity['first_name'] . ' ' . (string) $identity['last_name']);
                    }
                    if (
                        $fullName === '' || trim((string) $identity['photo_mime']) === ''
                        || trim((string) $identity['photo_sha256']) === '' || trim((string) $identity['school_email']) === ''
                    ) {
                        $incompleteProfiles[] = $targetUser;
                    }
                }
                if (
                    $schoolName === '' || $schoolAddress === '' || $principalName === ''
                    || $schoolName === 'Schulname im Team-Studio eintragen'
                ) {
                    $errors[] = 'Hinterlege zuerst Schulname, Anschrift und Schulleitung in den Verwaltungseinstellungen.';
                }
                if ($incompleteProfiles !== []) {
                    $errors[] = 'Für folgende Konten fehlen Name, Foto oder Schul-E-Mail: ' . implode(', ', $incompleteProfiles);
                }

                if ($errors === []) {
                    $schoolYearStart = stavoCurrentSchoolYearStart();
                    $db->beginTransaction();
                    foreach ($identitiesByUsername as $targetUser => $identity) {
                        $cardType = strtolower((string) $identity['role']) === 'student' ? 'student' : 'teacher';
                        $verificationId = bin2hex(random_bytes(16));
                        $db->prepare(
                            "UPDATE `stavo_identity_cards` SET `revoked_at` = CURRENT_TIMESTAMP
                             WHERE LOWER(`username`) = :username AND `card_type` = :card_type AND `revoked_at` IS NULL"
                        )->execute([':username' => $targetUser, ':card_type' => $cardType]);
                        $db->prepare(
                            "INSERT INTO `stavo_identity_cards`
                             (`id`, `username`, `card_type`, `issue_year`, `school_year_start`, `verification_id`, `school_name`, `school_address`, `principal_name`, `issued_by`, `revoked_at`)
                             VALUES (:id, :username, :card_type, :issue_year, :school_year_start, :verification_id, :school_name, :school_address, :principal_name, :issued_by, NULL)
                             ON DUPLICATE KEY UPDATE `verification_id` = VALUES(`verification_id`), `issued_by` = VALUES(`issued_by`),
                              `school_year_start` = VALUES(`school_year_start`), `school_name` = VALUES(`school_name`),
                              `school_address` = VALUES(`school_address`), `principal_name` = VALUES(`principal_name`),
                              `issued_at` = CURRENT_TIMESTAMP, `revoked_at` = NULL"
                        )->execute([
                            ':id' => 'idc_' . bin2hex(random_bytes(8)),
                            ':username' => $targetUser,
                            ':card_type' => $cardType,
                            ':issue_year' => (int) date('Y'),
                            ':school_year_start' => $schoolYearStart,
                            ':verification_id' => $verificationId,
                            ':school_name' => $schoolName,
                            ':school_address' => $schoolAddress,
                            ':principal_name' => $principalName,
                            ':issued_by' => $currentUser,
                        ]);
                    }
                    $db->commit();
                    $actionKey = $isBulkIssue ? 'identity.card.issue.bulk' : 'identity.card.issue';
                    stavoWriteAuditLog(
                        $db,
                        $currentUser,
                        $actionKey,
                        'identity_card',
                        (string) count($identitiesByUsername),
                        count($identitiesByUsername) . ' Ausweise · Schuljahr ' . stavoSchoolYearLabel($schoolYearStart)
                    );
                    $statusQuery = $isBulkIssue
                        ? '&status=bulk_cards_issued&count=' . count($identitiesByUsername)
                        : '&status=card_issued';
                    header('Location: profile.php?portal=' . rawurlencode($portal) . '&manage=1' . $statusQuery);
                    exit;
                }
            }
        }
    } elseif ($action === 'issue_document') {
        $targetUser = is_string($_POST['target_username'] ?? null) ? strtolower(trim($_POST['target_username'])) : '';
        $title = is_string($_POST['document_title'] ?? null) ? trim($_POST['document_title']) : '';
        $body = is_string($_POST['document_body'] ?? null) ? trim($_POST['document_body']) : '';
        if (!$canManageIdentity) {
            $errors[] = 'Keine Berechtigung zum Ausstellen von Schulbescheinigungen.';
        } else {
            $studentStmt = $db->prepare(
                "SELECT 1
                 FROM `stavo_users` u
                 INNER JOIN `stavo_students` s ON LOWER(s.`username`) = LOWER(u.`username`) AND s.`active` = 1
                 WHERE LOWER(u.`username`) = :username AND u.`role` = 'student' AND u.`active` = 1
                 LIMIT 1"
            );
            $studentStmt->execute([':username' => $targetUser]);
            if (
                !$studentStmt->fetchColumn() || $title === '' || $body === ''
                || mb_strlen($title, 'UTF-8') > 180 || mb_strlen($body, 'UTF-8') > 12000
            ) {
                $errors[] = 'Bitte ein aktives Schülerkonto sowie Titel und Inhalt der Bescheinigung angeben.';
            } else {
                $verificationId = bin2hex(random_bytes(16));
                $documentId = 'doc_' . bin2hex(random_bytes(8));
                $db->prepare(
                    "INSERT INTO `stavo_school_documents`
                     (`id`, `student_username`, `title`, `body`, `issue_date`, `verification_id`, `issued_by`)
                     VALUES (:id, :student_username, :title, :body, :issue_date, :verification_id, :issued_by)"
                )->execute([
                    ':id' => $documentId,
                    ':student_username' => $targetUser,
                    ':title' => $title,
                    ':body' => $body,
                    ':issue_date' => date('Y-m-d'),
                    ':verification_id' => $verificationId,
                    ':issued_by' => $currentUser,
                ]);
                stavoWriteAuditLog($db, $currentUser, 'identity.document.issue', 'school_document', $documentId, $targetUser . ' · ' . $title);
                header('Location: profile.php?portal=' . rawurlencode($portal) . '&manage=1&status=document_issued');
                exit;
            }
        }
    } elseif ($action === 'revoke_card' || $action === 'revoke_document') {
        $recordId = is_string($_POST['record_id'] ?? null) ? trim($_POST['record_id']) : '';
        if (!$canManageIdentity) {
            $errors[] = 'Keine Berechtigung zum Widerrufen einer Ausstellung.';
        } elseif ($action === 'revoke_card') {
            $db->prepare(
                "UPDATE `stavo_identity_cards` SET `revoked_at` = CURRENT_TIMESTAMP
                 WHERE `id` = :id AND `revoked_at` IS NULL"
            )->execute([':id' => $recordId]);
            stavoWriteAuditLog($db, $currentUser, 'identity.card.revoke', 'identity_card', $recordId, 'Ausweis widerrufen');
            header('Location: profile.php?portal=' . rawurlencode($portal) . '&manage=1&status=revoked');
            exit;
        } else {
            $db->prepare(
                "UPDATE `stavo_school_documents` SET `revoked_at` = CURRENT_TIMESTAMP
                 WHERE `id` = :id AND `revoked_at` IS NULL"
            )->execute([':id' => $recordId]);
            stavoWriteAuditLog($db, $currentUser, 'identity.document.revoke', 'school_document', $recordId, 'Bescheinigung widerrufen');
            header('Location: profile.php?portal=' . rawurlencode($portal) . '&manage=1&status=revoked');
            exit;
        }
    }
}

$profileStmt = $db->prepare("SELECT * FROM `stavo_user_profiles` WHERE LOWER(`username`) = :username LIMIT 1");
$profileStmt->execute([':username' => $currentUser]);
$myProfile = $profileStmt->fetch() ?: [];
$studentStmt = $db->prepare(
    "SELECT `id`, `first_name`, `last_name`, `display_name`, `class_label`, `active`
     FROM `stavo_students` WHERE LOWER(`username`) = :username LIMIT 1"
);
$studentStmt->execute([':username' => $currentUser]);
$myStudent = $studentStmt->fetch() ?: null;
$myName = $myStudent !== null
    ? (string) $myStudent['display_name']
    : trim((string) ($myProfile['first_name'] ?? '') . ' ' . (string) ($myProfile['last_name'] ?? ''));
if ($myName === '') {
    $myName = $currentUser;
}
$manageProfiles = $canManageIdentity && ($_GET['manage'] ?? '') === '1';
$cardsStmt = $db->prepare(
    "SELECT * FROM `stavo_identity_cards` WHERE LOWER(`username`) = :username ORDER BY `school_year_start` DESC, `issued_at` DESC LIMIT 10"
);
$cardsStmt->execute([':username' => $currentUser]);
$myCards = $cardsStmt->fetchAll();
$documents = [];
if (in_array($currentRole, ['student', 'parent'], true)) {
    if ($currentRole === 'student') {
        $documentsStmt = $db->prepare(
            "SELECT d.*, s.`display_name` FROM `stavo_school_documents` d
             INNER JOIN `stavo_students` s ON LOWER(s.`username`) = LOWER(d.`student_username`)
             WHERE LOWER(d.`student_username`) = :username AND s.`active` = 1
             ORDER BY d.`issue_date` DESC, d.`created_at` DESC LIMIT 30"
        );
        $documentsStmt->execute([':username' => $currentUser]);
        $documents = $documentsStmt->fetchAll();
    } else {
        $documentsStmt = $db->prepare(
            "SELECT DISTINCT d.*, s.`display_name` FROM `stavo_school_documents` d
             INNER JOIN `stavo_students` s ON LOWER(s.`username`) = LOWER(d.`student_username`)
             INNER JOIN `stavo_parent_students` ps ON ps.`student_id` = s.`id`
             WHERE LOWER(ps.`parent_username`) = :username
               AND s.`active` = 1 AND s.`share_with_parents` = 1
             ORDER BY d.`issue_date` DESC, d.`created_at` DESC LIMIT 30"
        );
        $documentsStmt->execute([':username' => $currentUser]);
        $documents = $documentsStmt->fetchAll();
    }
}

$managedAccounts = [];
$managedCards = [];
$managedDocuments = [];
$documentStudents = [];
if ($manageProfiles) {
    $managedAccounts = $db->query(
        "SELECT u.`username`, u.`role`, u.`active`,
                p.`school_email`, p.`phone`, p.`first_name` AS profile_first_name,
                p.`last_name` AS profile_last_name, p.`birth_date`, p.`photo_mime`,
                s.`id` AS student_id, s.`first_name` AS student_first_name,
                s.`last_name` AS student_last_name, s.`display_name` AS student_name,
                s.`class_label`
         FROM `stavo_users` u
         LEFT JOIN `stavo_user_profiles` p ON LOWER(p.`username`) = LOWER(u.`username`)
         LEFT JOIN `stavo_students` s ON LOWER(s.`username`) = LOWER(u.`username`) AND s.`active` = 1
         WHERE u.`active` = 1
         ORDER BY u.`role`, u.`username`"
    )->fetchAll();
    $managedCards = $db->query(
        "SELECT c.*, u.`role`, s.`display_name`
         FROM `stavo_identity_cards` c
         INNER JOIN `stavo_users` u ON LOWER(u.`username`) = LOWER(c.`username`)
         LEFT JOIN `stavo_students` s ON LOWER(s.`username`) = LOWER(c.`username`)
         ORDER BY c.`school_year_start` DESC, c.`issued_at` DESC, c.`username`"
    )->fetchAll();
    $managedDocuments = $db->query(
        "SELECT d.*, s.`display_name`
         FROM `stavo_school_documents` d
         LEFT JOIN `stavo_students` s ON LOWER(s.`username`) = LOWER(d.`student_username`)
         ORDER BY d.`issue_date` DESC, d.`created_at` DESC
         LIMIT 100"
    )->fetchAll();
    $documentStudents = array_values(array_filter(
        $managedAccounts,
        static fn(array $account): bool => (string) $account['role'] === 'student' && $account['student_id'] !== null
    ));
    $managedStudents = $documentStudents;
}
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>STAVO · Mein Profil</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .profile-field { min-width:0; margin-bottom:14px; }
    .profile-field label { display:block; color:var(--stavo-ink); font-size:.9rem; font-weight:650; margin-bottom:6px; }
    .profile-actions { display:flex; align-items:center; justify-content:flex-end; gap:8px; flex-wrap:wrap; }
    .profile-actions a { display:inline-flex; align-items:center; min-height:38px; padding:8px 13px; border:1px solid #d8c8df; border-radius:11px; background:#fff; color:var(--stavo-plum); font-size:.88rem; font-weight:650; line-height:1.2; text-decoration:none; transition:background-color .14s ease,transform .14s ease,box-shadow .14s ease; }
    .profile-actions a:hover { background:#f6effa; transform:translateY(-1px); box-shadow:0 5px 14px #27143a14; }
    .profile-actions a:focus-visible { outline:2px solid var(--stavo-plum); outline-offset:2px; }
    .profile-actions a.profile-action--primary { border-color:transparent; background:linear-gradient(135deg,var(--stavo-wine),var(--stavo-plum)); color:#fff; }
    .profile-actions a.profile-action--primary:hover { background:linear-gradient(135deg,#673d69,#4b2f58); }
    .profile-photo { width:112px; height:132px; border-radius:12px; object-fit:cover; background:#f2edff; }
    .profile-record { display:grid; grid-template-columns:minmax(0,1fr) auto; gap:12px; align-items:center; padding:12px 0; border-bottom:1px solid var(--stavo-line); }
    .profile-card { border:1px solid var(--stavo-line); border-radius:16px; padding:14px; margin:12px 0; }
    .bulk-card-list { display:grid; grid-template-columns:repeat(auto-fit,minmax(230px,1fr)); gap:6px; max-height:300px; overflow:auto; padding:8px; border:1px solid var(--stavo-line); border-radius:12px; }
    .bulk-card-option { display:flex; align-items:flex-start; gap:8px; padding:7px; border-radius:8px; cursor:pointer; }
    .bulk-card-option:hover { background:#f6effa; }
    .bulk-card-option input { margin-top:4px; }
    @media(max-width:640px) { .header-inner { align-items:flex-start; flex-direction:column; gap:12px; } .profile-actions { justify-content:flex-start; } }
    @media print { .site-header, .profile-actions, .profile-admin, .profile-form, .profile-record form { display:none !important; } body { background:#fff !important; } .surface { box-shadow:none !important; } }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php"><span class="brand-mark" aria-hidden="true">S</span><span>STAVO · Mein Profil<span class="brand-sub">Schul-E-Mail und persönliche Angaben</span></span></a>
    <nav class="profile-actions" aria-label="Profilnavigation">
      <?php if ($portal === 'teacher'): ?><a href="teachers.php">Lehrer-Portal</a><?php elseif ($portal === 'admin'): ?><a href="admin.php">Team-Studio</a><?php else: ?><a href="student_parent.php">Schüler- &amp; Elternbereich</a><?php endif; ?>
      <?php if ($canManageIdentity): ?><a class="profile-action--primary" href="profile.php?portal=<?= profileEscape($portal) ?>&amp;manage=1">Ausweise &amp; Bescheinigungen verwalten</a><?php endif; ?>
    </nav>
  </div>
</header>
<main class="container" style="padding:24px 0 56px;">
  <?php foreach ($notices as $notice): ?><div class="notice" style="margin-bottom:12px;"><?= profileEscape($notice) ?></div><?php endforeach; ?>
  <?php foreach ($errors as $error): ?><div class="sp-err" style="margin-bottom:12px;"><?= profileEscape($error) ?></div><?php endforeach; ?>
  <section class="surface" style="margin-bottom:18px;">
    <h1 style="margin:0 0 8px;font-size:1.35rem;color:var(--stavo-plum);">Mein Profil</h1>
    <div style="display:flex;gap:18px;align-items:flex-start;flex-wrap:wrap;">
      <?php if ((string) ($myProfile['photo_mime'] ?? '') !== '' && is_string($myProfile['photo_data'] ?? null)): ?>
        <img class="profile-photo" src="data:<?= profileEscape((string) $myProfile['photo_mime']) ?>;base64,<?= base64_encode((string) $myProfile['photo_data']) ?>" alt="Profilfoto">
      <?php else: ?>
        <div class="profile-photo" aria-label="Noch kein Profilfoto hinterlegt"></div>
      <?php endif; ?>
      <div style="flex:1;min-width:220px;">
        <div class="profile-field"><label>Name (wird von der Schule gepflegt)</label><div><?= profileEscape($myName) ?></div></div>
        <?php if ($myStudent !== null): ?><div class="profile-field"><label>Klasse</label><div><?= profileEscape((string) $myStudent['class_label']) ?></div></div><?php endif; ?>
        <div class="profile-field"><label>Geburtsdatum (wird von der Schule gepflegt)</label><div><?= profileEscape((string) ($myProfile['birth_date'] ?? '')) ?: 'Nicht hinterlegt' ?></div></div>
        <form class="profile-form" method="post">
          <input type="hidden" name="csrf_token" value="<?= profileEscape(profileCsrfToken()) ?>">
          <input type="hidden" name="action" value="save_own_profile">
          <input type="hidden" name="portal" value="<?= profileEscape($portal) ?>">
          <div class="grid-2">
            <div class="profile-field"><label for="school_email">Schul-E-Mail</label><input id="school_email" name="school_email" type="email" maxlength="254" value="<?= profileEscape((string) ($myProfile['school_email'] ?? '')) ?>" autocomplete="email"></div>
            <div class="profile-field"><label for="phone">Telefon (optional)</label><input id="phone" name="phone" type="tel" maxlength="40" value="<?= profileEscape((string) ($myProfile['phone'] ?? '')) ?>" autocomplete="tel"></div>
          </div>
          <button class="btn" type="submit">Kontaktangaben speichern</button>
        </form>
        <form class="profile-form" method="post" style="margin-top:12px;">
          <input type="hidden" name="csrf_token" value="<?= profileEscape(profileCsrfToken()) ?>">
          <input type="hidden" name="action" value="change_own_password">
          <input type="hidden" name="portal" value="<?= profileEscape($portal) ?>">
          <h2 style="margin:0 0 8px;font-size:1.05rem;color:var(--stavo-plum);">Passwort ändern</h2>
          <div class="grid-2">
            <div class="profile-field"><label for="old_password">Altes Passwort</label><input id="old_password" name="old_password" type="password" required autocomplete="current-password"></div>
            <div class="profile-field"><label for="new_password">Neues Passwort (mind. 12 Zeichen)</label><input id="new_password" name="new_password" type="password" required minlength="12" autocomplete="new-password"></div>
            <div class="profile-field"><label for="new_password_confirm">Neues Passwort wiederholen</label><input id="new_password_confirm" name="new_password_confirm" type="password" required minlength="12" autocomplete="new-password"></div>
          </div>
          <button class="btn" type="submit">Passwort ändern und Sitzungen beenden</button>
        </form>
        <h2 style="margin:12px 0 8px;font-size:1.05rem;color:var(--stavo-plum);">Mehr-Faktor-Authentifizierung (optional)</h2>
        <?php if ($mfaEnabled): ?>
          <p>MFA ist für dein Konto aktiviert und wird bei der Anmeldung abgefragt.</p>
          <form class="profile-form" method="post" style="margin-top:12px;">
            <input type="hidden" name="csrf_token" value="<?= profileEscape(profileCsrfToken()) ?>">
            <input type="hidden" name="action" value="reset_own_mfa">
            <input type="hidden" name="portal" value="<?= profileEscape($portal) ?>">
            <div class="profile-field">
              <label for="mfa_reset_password">Passwort zur Bestätigung</label>
              <input id="mfa_reset_password" name="current_password" type="password" required autocomplete="current-password">
            </div>
            <button class="btn btn-danger" type="submit">Meine MFA zurücksetzen</button>
          </form>
        <?php else: ?>
          <form class="profile-form" method="post" style="margin-top:12px;">
            <input type="hidden" name="csrf_token" value="<?= profileEscape(profileCsrfToken()) ?>">
            <input type="hidden" name="action" value="enable_mfa">
            <input type="hidden" name="portal" value="<?= profileEscape($portal) ?>">
            <p>Du kannst MFA freiwillig einrichten. Ohne Einrichtung meldest du dich weiterhin mit deinem Passwort an.</p>
            <button class="btn" type="submit">MFA freiwillig einrichten</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <section class="surface" style="margin-bottom:18px;">
    <h2 style="margin:0 0 8px;font-size:1.15rem;color:var(--stavo-plum);">Meine Schulausweise</h2>
    <?php if ($myCards === []): ?>
      <p style="color:var(--stavo-muted);">Für dein Konto wurde noch kein Schulausweis ausgestellt.</p>
    <?php else: ?>
      <?php foreach ($myCards as $card): ?>
        <div class="profile-record">
          <div><strong><?= (string) $card['card_type'] === 'student' ? 'Schülerausweis' : 'Lehrerausweis' ?> · Schuljahr <?= stavoSchoolYearLabel((int) $card['school_year_start']) ?></strong><div style="font-size:.84rem;color:var(--stavo-muted);">Digitale Verifikations-ID rotiert stündlich<?= $card['revoked_at'] !== null ? ' · widerrufen' : '' ?></div></div>
          <?php if ($card['revoked_at'] === null && (int) $card['school_year_start'] === stavoCurrentSchoolYearStart()): ?><a class="btn" href="id_card.php?id=<?= rawurlencode((string) $card['id']) ?>">Live-Ausweis öffnen</a><?php endif; ?>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </section>

  <?php if ($documents !== []): ?>
    <section class="surface" style="margin-bottom:18px;">
      <h2 style="margin:0 0 8px;font-size:1.15rem;color:var(--stavo-plum);">Von der Schule ausgestellte Bescheinigungen</h2>
      <?php foreach ($documents as $document): ?>
        <div class="profile-record">
          <div><strong><?= profileEscape((string) $document['title']) ?></strong><div style="font-size:.84rem;color:var(--stavo-muted);"><?= profileEscape((string) $document['display_name']) ?> · <?= profileEscape((string) $document['issue_date']) ?><?= $document['revoked_at'] !== null ? ' · widerrufen' : '' ?></div></div>
          <?php if ($document['revoked_at'] === null): ?><a class="btn" href="school_document.php?id=<?= rawurlencode((string) $document['id']) ?>&amp;portal=<?= profileEscape($portal) ?>">Öffnen / drucken</a><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>

  <?php if ($manageProfiles): ?>
    <section class="surface profile-admin" style="margin-bottom:18px;">
      <h2 style="margin:0 0 8px;font-size:1.2rem;color:var(--stavo-plum);">Schulprofile verwalten</h2>
      <p style="margin:0 0 14px;color:var(--stavo-muted);">Nur berechtigte Schuladministration kann Namen, Geburtsdaten und Fotos ändern. Eine Schul-E-Mail kann von der Person selbst oder der Schule gepflegt werden.</p>
      <?php if ($managedStudents !== []): ?>
        <form method="post" class="profile-card" style="background:#fbf9ff;">
          <input type="hidden" name="csrf_token" value="<?= profileEscape(profileCsrfToken()) ?>">
          <input type="hidden" name="action" value="issue_cards_bulk">
          <fieldset style="border:0;padding:0;margin:0;">
            <legend style="font-weight:750;color:var(--stavo-plum);margin-bottom:6px;">Mehrere Schülerausweise gleichzeitig ausstellen oder erneuern</legend>
            <p style="margin:0 0 10px;color:var(--stavo-muted);font-size:.9rem;">Wähle alle gewünschten Schüler:innen aus. Bei einer Erneuerung wird der bisherige Ausweis der ausgewählten Person widerrufen.</p>
            <div class="bulk-card-list">
              <?php foreach ($managedStudents as $studentAccount): ?>
                <label class="bulk-card-option">
                  <input type="checkbox" name="target_usernames[]" value="<?= profileEscape((string) $studentAccount['username']) ?>">
                  <span><strong><?= profileEscape((string) $studentAccount['student_name']) ?></strong><br><small><?= profileEscape((string) $studentAccount['class_label']) ?> · <?= profileEscape((string) $studentAccount['username']) ?></small></span>
                </label>
              <?php endforeach; ?>
            </div>
          </fieldset>
          <button class="btn" type="submit" style="margin-top:12px;">Ausweise für Auswahl ausstellen / erneuern</button>
        </form>
      <?php endif; ?>
      <?php foreach ($managedAccounts as $account):
          $accountName = $account['student_name'] !== null
              ? (string) $account['student_name']
              : trim((string) ($account['profile_first_name'] ?? '') . ' ' . (string) ($account['profile_last_name'] ?? ''));
          $firstValue = $account['student_id'] !== null
              ? (string) $account['student_first_name']
              : (string) ($account['profile_first_name'] ?? '');
          $lastValue = $account['student_id'] !== null
              ? (string) $account['student_last_name']
              : (string) ($account['profile_last_name'] ?? '');
      ?>
        <details class="profile-card">
          <summary><strong><?= profileEscape($accountName !== '' ? $accountName : (string) $account['username']) ?></strong> · <?= profileEscape((string) $account['role']) ?> · <?= profileEscape((string) $account['username']) ?><?= $account['student_id'] !== null ? ' · Klasse ' . profileEscape((string) $account['class_label']) : '' ?></summary>
          <form method="post" enctype="multipart/form-data" style="margin-top:14px;">
            <input type="hidden" name="csrf_token" value="<?= profileEscape(profileCsrfToken()) ?>">
            <input type="hidden" name="action" value="admin_save_profile">
            <input type="hidden" name="target_username" value="<?= profileEscape((string) $account['username']) ?>">
            <div class="grid-2">
              <div class="profile-field"><label>Vorname</label><input name="first_name" type="text" maxlength="80" required value="<?= profileEscape($firstValue) ?>"></div>
              <div class="profile-field"><label>Nachname</label><input name="last_name" type="text" maxlength="80" required value="<?= profileEscape($lastValue) ?>"></div>
              <div class="profile-field"><label>Schul-E-Mail</label><input name="school_email" type="email" maxlength="254" value="<?= profileEscape((string) ($account['school_email'] ?? '')) ?>"></div>
              <div class="profile-field"><label>Telefon</label><input name="phone" type="tel" maxlength="40" value="<?= profileEscape((string) ($account['phone'] ?? '')) ?>"></div>
              <div class="profile-field"><label>Geburtsdatum</label><input name="birth_date" type="date" value="<?= profileEscape((string) ($account['birth_date'] ?? '')) ?>"></div>
              <div class="profile-field"><label>Schulfoto (JPEG, PNG oder WebP, max. 5 MB)</label><input name="profile_photo" type="file" accept="image/jpeg,image/png,image/webp"></div>
            </div>
            <?php if ((string) ($account['photo_mime'] ?? '') !== ''): ?><label><input type="checkbox" name="remove_photo" value="1"> Vorhandenes Foto entfernen</label><?php endif; ?>
            <button class="btn" type="submit">Geschütztes Profil speichern</button>
          </form>
          <?php if (in_array((string) $account['role'], ['student', 'teacher'], true)): ?>
            <form method="post" style="margin-top:10px;">
              <input type="hidden" name="csrf_token" value="<?= profileEscape(profileCsrfToken()) ?>">
              <input type="hidden" name="action" value="issue_card">
              <input type="hidden" name="target_username" value="<?= profileEscape((string) $account['username']) ?>">
              <button class="btn" type="submit">Ausweis fürs Schuljahr ausstellen / erneuern</button>
            </form>
          <?php endif; ?>
        </details>
      <?php endforeach; ?>
    </section>

    <section class="surface profile-admin" style="margin-bottom:18px;">
      <h2 style="margin:0 0 8px;font-size:1.2rem;color:var(--stavo-plum);">Schulbescheinigung ausstellen</h2>
      <?php if ($documentStudents === []): ?>
        <p>Es gibt keine aktiven Schülerkonten mit zugeordnetem Schülerprofil.</p>
      <?php else: ?>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= profileEscape(profileCsrfToken()) ?>">
          <input type="hidden" name="action" value="issue_document">
          <div class="grid-2">
            <div class="profile-field"><label for="document_student">Schüler:in</label><select id="document_student" name="target_username" required><?php foreach ($documentStudents as $studentAccount): ?><option value="<?= profileEscape((string) $studentAccount['username']) ?>"><?= profileEscape((string) $studentAccount['student_name']) ?> · <?= profileEscape((string) $studentAccount['class_label']) ?></option><?php endforeach; ?></select></div>
            <div class="profile-field"><label for="document_title">Dokumenttitel</label><input id="document_title" name="document_title" type="text" maxlength="180" required placeholder="z. B. Schulbescheinigung"></div>
          </div>
          <div class="profile-field"><label for="document_body">Bescheinigungstext</label><textarea id="document_body" name="document_body" rows="7" maxlength="12000" required></textarea></div>
          <button class="btn" type="submit">Bescheinigung ausstellen</button>
        </form>
      <?php endif; ?>
    </section>

    <section class="surface profile-admin">
      <h2 style="margin:0 0 8px;font-size:1.2rem;color:var(--stavo-plum);">Ausgestellte Nachweise</h2>
      <p style="margin:0 0 12px;color:var(--stavo-muted);font-size:.9rem;">Der Live-QR-Code und die Verifikations-ID wechseln stündlich; deshalb sind Ausdrucke nicht gültig. Die Echtheit wird durch die aktuelle Serverprüfung bestätigt, nicht durch ein kopierbares Bildzeichen.</p>
      <?php foreach ($managedCards as $card): ?>
        <div class="profile-record">
          <div><strong><?= (string) $card['card_type'] === 'student' ? 'Schülerausweis' : 'Lehrerausweis' ?> · <?= profileEscape((string) ($card['display_name'] ?? $card['username'])) ?></strong><div style="font-size:.84rem;color:var(--stavo-muted);">Schuljahr <?= stavoSchoolYearLabel((int) $card['school_year_start']) ?> · Verifikations-ID rotiert stündlich<?= $card['revoked_at'] !== null ? ' · widerrufen' : '' ?></div></div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <?php if ($card['revoked_at'] === null && (int) $card['school_year_start'] === stavoCurrentSchoolYearStart()): ?><a class="btn btn-sm" href="id_card.php?id=<?= rawurlencode((string) $card['id']) ?>&amp;portal=admin">Live ansehen</a><?php endif; ?>
            <?php if ($card['revoked_at'] === null): ?><form method="post" data-confirm="Ausweis widerrufen?"><input type="hidden" name="csrf_token" value="<?= profileEscape(profileCsrfToken()) ?>"><input type="hidden" name="action" value="revoke_card"><input type="hidden" name="record_id" value="<?= profileEscape((string) $card['id']) ?>"><button class="btn btn-sm btn-danger" type="submit">Widerrufen</button></form><?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
      <?php foreach ($managedDocuments as $document): ?>
        <div class="profile-record">
          <div><strong><?= profileEscape((string) $document['title']) ?> · <?= profileEscape((string) ($document['display_name'] ?? $document['student_username'])) ?></strong><div style="font-size:.84rem;color:var(--stavo-muted);"><?= profileEscape((string) $document['issue_date']) ?> · <?= profileEscape((string) $document['verification_id']) ?><?= $document['revoked_at'] !== null ? ' · widerrufen' : '' ?></div></div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <?php if ($document['revoked_at'] === null): ?><a class="btn btn-sm" href="school_document.php?id=<?= rawurlencode((string) $document['id']) ?>&amp;portal=admin">Ansehen</a><form method="post" data-confirm="Bescheinigung widerrufen?"><input type="hidden" name="csrf_token" value="<?= profileEscape(profileCsrfToken()) ?>"><input type="hidden" name="action" value="revoke_document"><input type="hidden" name="record_id" value="<?= profileEscape((string) $document['id']) ?>"><button class="btn btn-sm btn-danger" type="submit">Widerrufen</button></form><?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>
</main>
<script src="assets/security-ui.js" defer></script>
</body>
</html>
