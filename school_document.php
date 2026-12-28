<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();
if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

$db = stavoDb();
$documentId = is_string($_GET['id'] ?? null) ? trim($_GET['id']) : '';
$stmt = $db->prepare(
    "SELECT d.*, s.`display_name`, s.`class_label`, s.`active` AS student_active,
            p.`school_email`, settings.`meta_value` AS settings_json
     FROM `stavo_school_documents` d
     INNER JOIN `stavo_students` s ON LOWER(s.`username`) = LOWER(d.`student_username`)
     LEFT JOIN `stavo_user_profiles` p ON LOWER(p.`username`) = LOWER(d.`student_username`)
     LEFT JOIN `stavo_meta` settings ON settings.`meta_key` = 'settings'
     WHERE d.`id` = :id LIMIT 1"
);
$stmt->execute([':id' => $documentId]);
$document = $stmt->fetch();
if (!$document || $document['revoked_at'] !== null || (int) $document['student_active'] !== 1) {
    http_response_code(404);
    exit('Bescheinigung nicht gefunden oder widerrufen.');
}
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');

$username = strtolower((string) $document['student_username']);
$sessionUsers = [
    $_SESSION['stavo_sp_user'] ?? null,
    $_SESSION['stavo_teacher_user'] ?? null,
    $_SESSION['stavo_db_user'] ?? null,
];
$isOwner = false;
$isAllowedParent = false;
$isManager = false;
$activeAccountStmt = $db->prepare(
    "SELECT 1 FROM `stavo_users` WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1"
);
foreach ($sessionUsers as $sessionUser) {
    if (!is_string($sessionUser) || $sessionUser === '') {
        continue;
    }
    $sessionUser = strtolower(trim($sessionUser));
    $activeAccountStmt->execute([':username' => $sessionUser]);
    if (!$activeAccountStmt->fetchColumn()) {
        continue;
    }
    if ($sessionUser === $username) {
        $isOwner = true;
    }
    $parentStmt = $db->prepare(
        "SELECT 1 FROM `stavo_parent_students` ps
         INNER JOIN `stavo_students` s ON s.`id` = ps.`student_id`
         WHERE LOWER(ps.`parent_username`) = :parent AND LOWER(s.`username`) = :student
           AND s.`active` = 1 AND s.`share_with_parents` = 1 LIMIT 1"
    );
    $parentStmt->execute([':parent' => $sessionUser, ':student' => $username]);
    $isAllowedParent = $isAllowedParent || (bool) $parentStmt->fetchColumn();
    $isManager = $isManager || stavoHasPermission($db, $sessionUser, 'identity.manage');
}
if (!$isOwner && !$isAllowedParent && !$isManager) {
    http_response_code(403);
    exit('Bitte melde dich mit einem berechtigten Konto an, um diese Bescheinigung anzusehen.');
}

$settings = json_decode((string) ($document['settings_json'] ?: '{}'), true);
$schoolName = is_array($settings) ? (string) ($settings['school_line'] ?? '') : '';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars((string) $document['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> · STAVO</title>
  <style>
    *{box-sizing:border-box}body{margin:0;padding:24px;color:#33243a;background:#f4efff;font-family:Arial,sans-serif}
    .actions{max-width:820px;margin:0 auto 14px;text-align:right}.paper{width:min(820px,100%);min-height:1000px;margin:0 auto;padding:58px 64px;background:#fff;border:1px solid #e6deea;box-shadow:0 12px 32px #27143a20}
    .brand{color:#704b75;font-weight:800;letter-spacing:.08em;font-size:1.35rem}.school{margin:5px 0 42px;color:#65596b}
    h1{font-size:1.65rem;color:#573961;margin-bottom:32px}.body{white-space:pre-wrap;line-height:1.65;min-height:340px}
    .seal{margin:32px 0 0 auto;width:max-content;max-width:100%;padding:12px 16px;border:2px solid #855b8c;border-radius:14px;color:#65396f}
    .verification{margin-top:42px;padding-top:12px;border-top:1px solid #ddd2e2;font-size:.82rem;color:#65596b;overflow-wrap:anywhere}
    @media print{body{padding:0;background:#fff}.actions{display:none}.paper{width:100%;min-height:0;border:0;box-shadow:none;padding:20mm}}
  </style>
</head>
<body>
  <div class="actions"><button type="button" data-print>Drucken / als PDF speichern</button></div>
  <main class="paper">
    <div class="brand">STAVO</div>
    <div class="school"><?= htmlspecialchars($schoolName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
    <h1><?= htmlspecialchars((string) $document['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h1>
    <p><strong>Ausgestellt für:</strong> <?= htmlspecialchars((string) $document['display_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?><?= trim((string) $document['class_label']) !== '' ? ' · Klasse ' . htmlspecialchars((string) $document['class_label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '' ?></p>
    <div class="body"><?= htmlspecialchars((string) $document['body'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
    <div>Ausstellungsdatum: <?= htmlspecialchars((string) $document['issue_date'], ENT_QUOTES, 'UTF-8') ?></div>
    <div class="seal"><strong>Digital ausgestellt durch STAVO</strong><br>Verifikations-ID: <?= htmlspecialchars((string) $document['verification_id'], ENT_QUOTES, 'UTF-8') ?></div>
    <div class="verification">Bescheinigung online prüfen: <a href="verify.php?code=<?= rawurlencode((string) $document['verification_id']) ?>">verify.php?code=<?= htmlspecialchars((string) $document['verification_id'], ENT_QUOTES, 'UTF-8') ?></a></div>
  </main>
<script src="assets/security-ui.js" defer></script>
</body>
</html>
