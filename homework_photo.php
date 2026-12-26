<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();
stavoSendSecurityHeaders();

if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

$db = stavoDb();
$homeworkId = is_string($_GET['homework_id'] ?? null) ? trim($_GET['homework_id']) : '';
$studentId = is_string($_GET['student_id'] ?? null) ? trim($_GET['student_id']) : '';
$authorized = false;

$teacherUser = isset($_SESSION['stavo_teacher_user']) && is_string($_SESSION['stavo_teacher_user'])
    ? strtolower(trim($_SESSION['stavo_teacher_user']))
    : '';
if ($teacherUser !== '' && stavoHasPermission($db, $teacherUser, 'homework.review')) {
    $teacherStmt = $db->prepare(
        "SELECT 1
         FROM `stavo_homework_submissions` sub
         INNER JOIN `stavo_homework` h ON h.`id` = sub.`homework_id`
         WHERE sub.`homework_id` = :homework_id AND sub.`student_id` = :student_id
           AND LOWER(h.`teacher_user`) = :teacher_user
         LIMIT 1"
    );
    $teacherStmt->execute([
        ':homework_id' => $homeworkId,
        ':student_id' => $studentId,
        ':teacher_user' => $teacherUser,
    ]);
    $authorized = (bool) $teacherStmt->fetchColumn();
}

$spUser = isset($_SESSION['stavo_sp_user']) && is_string($_SESSION['stavo_sp_user'])
    ? strtolower(trim($_SESSION['stavo_sp_user']))
    : '';
if (!$authorized && $spUser !== '' && stavoHasPermission($db, $spUser, 'homework.view')) {
    $accountStmt = $db->prepare(
        "SELECT `role` FROM `stavo_users`
         WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1"
    );
    $accountStmt->execute([':username' => $spUser]);
    $spRole = strtolower((string) ($accountStmt->fetchColumn() ?? ''));
    if (in_array($spRole, ['student', 'parent'], true)) {
        if ($spRole === 'student') {
            $studentStmt = $db->prepare(
                "SELECT 1
                 FROM `stavo_homework_submissions` sub
                 INNER JOIN `stavo_homework` h ON h.`id` = sub.`homework_id`
                 INNER JOIN `stavo_students` s ON s.`id` = sub.`student_id`
                 WHERE sub.`homework_id` = :homework_id AND sub.`student_id` = :student_id
                   AND LOWER(s.`username`) = :username AND s.`active` = 1
                   AND h.`class_name` = s.`class_label`
                 LIMIT 1"
            );
            $studentStmt->execute([
                ':homework_id' => $homeworkId,
                ':student_id' => $studentId,
                ':username' => $spUser,
            ]);
            $authorized = (bool) $studentStmt->fetchColumn();
        } else {
            $parentStmt = $db->prepare(
                "SELECT 1
                 FROM `stavo_homework_submissions` sub
                 INNER JOIN `stavo_homework` h ON h.`id` = sub.`homework_id`
                 INNER JOIN `stavo_parent_students` ps ON ps.`student_id` = sub.`student_id`
                 INNER JOIN `stavo_students` s ON s.`id` = ps.`student_id`
                 WHERE sub.`homework_id` = :homework_id AND sub.`student_id` = :student_id
                   AND LOWER(ps.`parent_username`) = :username
                   AND s.`active` = 1 AND s.`share_with_parents` = 1
                   AND h.`class_name` = s.`class_label`
                 LIMIT 1"
            );
            $parentStmt->execute([
                ':homework_id' => $homeworkId,
                ':student_id' => $studentId,
                ':username' => $spUser,
            ]);
            $authorized = (bool) $parentStmt->fetchColumn();
        }
    }
}

if (!$authorized) {
    http_response_code(404);
    exit;
}

$photoStmt = $db->prepare(
    "SELECT sub.`photo_mime`, sub.`photo_data`
     FROM `stavo_homework_submissions` sub
     WHERE sub.`homework_id` = :homework_id AND sub.`student_id` = :student_id LIMIT 1"
);
$photoStmt->execute([':homework_id' => $homeworkId, ':student_id' => $studentId]);
$photo = $photoStmt->fetch(PDO::FETCH_ASSOC);
$allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
if (!$photo || !in_array((string) $photo['photo_mime'], $allowedMimes, true)) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . (string) $photo['photo_mime']);
header('Content-Length: ' . strlen((string) $photo['photo_data']));
header('Content-Disposition: inline; filename="stavo-hausaufgabe"');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
echo $photo['photo_data'];
