<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();

if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

function th(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tCsrfToken(): string
{
    if (empty($_SESSION['t_csrf_token'])) {
        $_SESSION['t_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['t_csrf_token'];
}

function teacherIntegerValue(mixed $value): int|false
{
    if (!is_string($value) && !is_int($value)) {
        return false;
    }
    return filter_var($value, FILTER_VALIDATE_INT);
}

function teacherGradeDecimal(mixed $value): string|false|null
{
    if (!is_string($value) && !is_int($value) && !is_float($value)) {
        return false;
    }
    $raw = trim((string) $value);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^\d{1,6}(?:[.,]\d{1,2})?$/', $raw) !== 1) {
        return false;
    }
    $normalized = (float) str_replace(',', '.', $raw);
    if ($normalized > 999999.99) {
        return false;
    }
    return number_format($normalized, 2, '.', '');
}

function verifyTCsrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(tCsrfToken(), $token);
}

function teacherHomeworkLessons(PDO $db, string $username, string $className, string $lessonDate, bool $includeEmptySubjects = false): array
{
    $weekday = (int) date('N', strtotime($lessonDate));
    if ($weekday < 1 || $weekday > 5) {
        return [];
    }

    $scheduleStmt = $db->prepare(
        "SELECT `id`, `class_name`, `period_number`, `period_count`, `subject`, `teacher`, `teacher_user`
         FROM `stavo_timetable_entries`
         WHERE `class_name` = :class_name AND `weekday` = :weekday
         ORDER BY `period_number`"
    );
    $scheduleStmt->execute([':class_name' => $className, ':weekday' => $weekday]);
    $schedule = $scheduleStmt->fetchAll();

    $substitutionStmt = $db->prepare(
        "SELECT `id`, `period_number`, `period_count`, `status`, `subject`, `teacher`, `teacher_user`
         FROM `stavo_substitutions`
         WHERE `substitute_date` = :lesson_date AND `class_name` = :class_name
         ORDER BY `period_number`"
    );
    $substitutionStmt->execute([':lesson_date' => $lessonDate, ':class_name' => $className]);
    $scheduleByPeriod = [];
    foreach ($schedule as $lesson) {
        $start = (int) $lesson['period_number'];
        $count = max(1, min(2, (int) $lesson['period_count']));
        for ($offset = 0; $offset < $count; $offset++) {
            $scheduleByPeriod[$start + $offset] = $lesson;
        }
    }

    $substitutionsByPeriod = [];
    foreach ($substitutionStmt->fetchAll() as $substitution) {
        $start = (int) $substitution['period_number'];
        $count = max(1, min(2, (int) $substitution['period_count']));
        for ($offset = 0; $offset < $count; $offset++) {
            $substitutionsByPeriod[$start + $offset] = $substitution;
        }
    }

    $periodLessons = [];
    for ($period = 1; $period <= 9; $period++) {
        $lesson = $scheduleByPeriod[$period] ?? null;
        $substitution = $substitutionsByPeriod[$period] ?? null;
        if ($substitution !== null) {
            if ((string) $substitution['status'] === 'cancelled') {
                continue;
            }
            $assignedUser = strtolower(trim((string) $substitution['teacher_user']));
            if (
                ($assignedUser !== '' && $assignedUser !== $username)
                || ($assignedUser === '' && (
                    $lesson === null
                    || strtolower(trim((string) $lesson['teacher_user'])) !== $username
                ))
                || ($assignedUser === '' && trim((string) $substitution['teacher']) !== ''
                    && $lesson !== null
                    && mb_strtolower(trim((string) $substitution['teacher']), 'UTF-8')
                        !== mb_strtolower(trim((string) $lesson['teacher']), 'UTF-8'))
            ) {
                continue;
            }
            $subject = trim((string) $substitution['subject'])
                ?: trim((string) ($lesson['subject'] ?? ''));
            $teacher = trim((string) $substitution['teacher'])
                ?: trim((string) ($lesson['teacher'] ?? ''));
            $sourceId = 'sub:' . (string) $substitution['id'];
        } else {
            if ($lesson === null || strtolower(trim((string) $lesson['teacher_user'])) !== $username) {
                continue;
            }
            $subject = trim((string) $lesson['subject']);
            $teacher = trim((string) $lesson['teacher']);
            $sourceId = 'schedule:' . (string) $lesson['id'];
        }
        if (!$includeEmptySubjects && $subject === '') {
            continue;
        }
        $periodLessons[] = [
            'period_number' => $period,
            'source_id' => $sourceId,
            'subject' => $subject,
            'teacher' => $teacher,
        ];
    }

    $lessons = [];
    foreach ($periodLessons as $periodLesson) {
        $lastIndex = count($lessons) - 1;
        if (
            $lastIndex >= 0
            && $lessons[$lastIndex]['source_id'] === $periodLesson['source_id']
            && $lessons[$lastIndex]['period_number'] + $lessons[$lastIndex]['period_count'] === $periodLesson['period_number']
            && $lessons[$lastIndex]['period_count'] < 2
        ) {
            $lessons[$lastIndex]['period_count']++;
        } else {
            $lessons[] = [
                'period_number' => $periodLesson['period_number'],
                'period_count' => 1,
                'subject' => $periodLesson['subject'],
                'teacher' => $periodLesson['teacher'],
                'source_id' => $periodLesson['source_id'],
            ];
        }
    }
    foreach ($lessons as &$lesson) {
        unset($lesson['source_id']);
    }
    unset($lesson);
    usort($lessons, static fn(array $a, array $b): int => $a['period_number'] <=> $b['period_number']);
    return $lessons;
}

function teacherMayManageStudent(PDO $db, string $username, string $studentId): bool
{
    $stmt = $db->prepare(
        "SELECT 1
         FROM `stavo_students` s
         WHERE s.`id` = :student_id AND s.`active` = 1
           AND (
             EXISTS (
               SELECT 1 FROM `stavo_timetable_entries` t
               WHERE t.`class_name` = s.`class_label` AND LOWER(t.`teacher_user`) = :teacher_schedule
             )
             OR EXISTS (
               SELECT 1 FROM `stavo_substitutions` sub
               WHERE sub.`class_name` = s.`class_label`
                 AND LOWER(sub.`teacher_user`) = :teacher_substitution
                 AND sub.`substitute_date` BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                     AND DATE_ADD(CURDATE(), INTERVAL 180 DAY)
                 AND sub.`status` = 'changed'
             )
           )
         LIMIT 1"
    );
    $stmt->execute([
        ':student_id' => $studentId,
        ':teacher_schedule' => strtolower($username),
        ':teacher_substitution' => strtolower($username),
    ]);
    return (bool) $stmt->fetchColumn();
}

function teacherAssignedLessonPeriods(array $lessons): array
{
    $periods = [];
    foreach ($lessons as $lesson) {
        $start = (int) $lesson['period_number'];
        $count = max(1, min(2, (int) $lesson['period_count']));
        for ($offset = 0; $offset < $count; $offset++) {
            $period = $start + $offset;
            $periods[$period] = [
                'period_number' => $period,
                'subject' => (string) $lesson['subject'],
            ];
        }
    }
    ksort($periods);
    return array_values($periods);
}

$db = stavoDb();
$notices = [];
$errors = [];
$disambiguationPrompt = null;

if (isset($_GET['logout'])) {
    if (!empty($_SESSION['stavo_teacher_user'])) {
        stavoWriteAuditLog($db, (string) $_SESSION['stavo_teacher_user'], 'auth.teacher_logout', 'session', '', 'Logout Lehrer-Portal');
    }
    unset($_SESSION['stavo_teacher_user'], $_SESSION['stavo_teacher_role']);
    header('Location: teachers.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'teacher_login') {
    if (!verifyTCsrf()) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        $u = strtolower(trim((string) ($_POST['username'] ?? '')));
        $p = (string) ($_POST['password'] ?? '');
        if (!verifyDbCredentials($u, $p)) {
            $errors[] = stavoConsumeRateLimitNotice()
                ? 'Zu viele Anmeldeversuche. Bitte warte 15 Minuten und versuche es erneut.'
                : 'Benutzername oder Passwort ungültig.';
        } else {
            $rStmt = $db->prepare("SELECT `role` FROM `stavo_users` WHERE LOWER(`username`) = :u AND `active` = 1 LIMIT 1");
            $rStmt->execute([':u' => $u]);
            $role = strtolower((string) ($rStmt->fetchColumn() ?? ''));
            if ($role === '' || !stavoHasPermission($db, $u, 'teacher.portal.view')) {
                $errors[] = 'Dieser Account hat keinen Zugang zum Lehrer-Portal.';
            } else {
                if (stavoUserRequiresMfa($db, $u)) {
                    stavoBeginMfaChallenge($u, 'teacher');
                    header('Location: mfa.php');
                    exit;
                }
                session_regenerate_id(true);
                $_SESSION['stavo_teacher_user'] = $u;
                $_SESSION['stavo_teacher_role'] = $role;
                stavoMarkAuthenticatedSession();
                stavoSyncSessionPasswordGeneration($db, $u);
                stavoWriteAuditLog($db, $u, 'auth.teacher_login', 'session', $u, 'Login Lehrer-Portal');
                header('Location: teachers.php');
                exit;
            }
        }
    }
}

$tUser = isset($_SESSION['stavo_teacher_user']) && is_string($_SESSION['stavo_teacher_user']) && $_SESSION['stavo_teacher_user'] !== ''
    ? strtolower(trim($_SESSION['stavo_teacher_user']))
    : null;
$tRole = '';
if ($tUser !== null) {
    $accountStmt = $db->prepare("SELECT `role` FROM `stavo_users` WHERE LOWER(`username`) = :u AND `active` = 1 LIMIT 1");
    $accountStmt->execute([':u' => $tUser]);
    $tRole = strtolower((string) ($accountStmt->fetchColumn() ?? ''));
    if ($tRole === '' || !stavoHasPermission($db, $tUser, 'teacher.portal.view')) {
        unset($_SESSION['stavo_teacher_user'], $_SESSION['stavo_teacher_role']);
        $tUser = null;
    } else {
        $_SESSION['stavo_teacher_role'] = $tRole;
    }
}

$allStudents = $tUser !== null && stavoHasPermission($db, $tUser, 'students.view')
    ? $db->query("SELECT `id`, `first_name`, `last_name`, `display_name`, `class_label` FROM `stavo_students` WHERE `active` = 1 ORDER BY `class_label` ASC, `last_name` ASC, `first_name` ASC")->fetchAll()
    : [];
$allClasses = $tUser !== null && stavoHasPermission($db, $tUser, 'students.view')
    ? $db->query("SELECT * FROM `stavo_classes` ORDER BY `sort_order` ASC, `class_name` ASC")->fetchAll()
    : [];
$allClassTeachers = [];
if ($allClasses !== []) {
    foreach ($db->query(
        "SELECT `class_id`, `teacher_name` FROM `stavo_class_teachers` ORDER BY `class_id`, `sort_order`, `teacher_name`"
    )->fetchAll() as $teacherRow) {
        $allClassTeachers[(string) $teacherRow['class_id']][] = (string) $teacherRow['teacher_name'];
    }
}

if ($tUser !== null && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'quick_classbook') {
    if (!verifyTCsrf()) {
        $errors[] = 'Sicherheitstoken abgelaufen.';
    } elseif (!stavoHasPermission($db, $tUser, 'classbook.create')) {
        $errors[] = 'Keine Berechtigung zum Anlegen von Klassenbuch-Einträgen.';
    } else {
        $topic = trim((string) ($_POST['topic_summary'] ?? ''));
        $eDate = trim((string) ($_POST['entry_date'] ?? date('Y-m-d')));
        if ($topic === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $eDate)) {
            $errors[] = 'Bitte ein gültiges Datum und ein Thema angeben.';
        } else {
            $byId = [];
            foreach ($allStudents as $stRow) {
                $byId[(string) $stRow['id']] = $stRow;
            }

            $selectedStudentIds = [];
            if (!empty($_POST['selected_student_ids']) && is_array($_POST['selected_student_ids'])) {
                foreach ($_POST['selected_student_ids'] as $rawSid) {
                    $sid = trim((string) $rawSid);
                    if ($sid !== '' && isset($byId[$sid])) {
                        $selectedStudentIds[$sid] = $sid;
                    }
                }
            }

            $selectedClasses = [];
            if (!empty($_POST['selected_classes']) && is_array($_POST['selected_classes'])) {
                foreach ($_POST['selected_classes'] as $rawCls) {
                    $cVal = trim((string) $rawCls);
                    if ($cVal !== '') {
                        $selectedClasses[$cVal] = $cVal;
                    }
                }
            }

            $rawTokens = array_values(array_filter(array_map(
                static fn(string $s): string => trim($s),
                explode(',', (string) ($_POST['attendees_csv'] ?? ''))
            ), static fn(string $s): bool => $s !== ''));

            $resolved = stavoResolveStudentMentions($rawTokens, $allStudents);
            foreach ($resolved['resolved_student_ids'] as $rSid) {
                if (isset($byId[$rSid])) {
                    $selectedStudentIds[$rSid] = $rSid;
                }
            }

            $forceSave = !empty($_POST['force_save_ambiguity']);

            if (!empty($resolved['ambiguous_groups']) && !$forceSave) {
                $disambiguationPrompt = [
                    'form_data' => [
                        'entry_date' => $eDate,
                        'slot_label' => trim((string) ($_POST['slot_label'] ?? '1. Pause')) ?: '1. Pause',
                        'group_or_class' => trim((string) ($_POST['group_or_class'] ?? 'Allgemein')) ?: 'Allgemein',
                        'room_label' => trim((string) ($_POST['room_label'] ?? 'Schulbereich')) ?: 'Schulbereich',
                        'mood_tag' => trim((string) ($_POST['mood_tag'] ?? 'Ruhig & offen')) ?: 'Ruhig & offen',
                        'topic_summary' => $topic,
                        'notes' => trim((string) ($_POST['notes'] ?? '')),
                        'follow_up' => trim((string) ($_POST['follow_up'] ?? '')),
                        'attendees_csv' => (string) ($_POST['attendees_csv'] ?? ''),
                        'selected_student_ids' => array_values($selectedStudentIds),
                        'selected_classes' => array_values($selectedClasses),
                        'visible_to_students' => !empty($_POST['visible_to_students']) ? 1 : 0,
                        'visible_to_parents' => !empty($_POST['visible_to_parents']) ? 1 : 0,
                    ],
                    'ambiguous_groups' => $resolved['ambiguous_groups'],
                ];
            } else {
                $attendeeLabels = [];
                foreach ($selectedClasses as $cLbl) {
                    $attendeeLabels[] = 'Klasse ' . $cLbl;
                }
                foreach ($selectedStudentIds as $sid) {
                    $stInfo = $byId[$sid];
                    $clsPart = trim((string) ($stInfo['class_label'] ?? ''));
                    $attendeeLabels[] = (string) $stInfo['display_name'] . ($clsPart !== '' ? ' (' . $clsPart . ')' : '');
                }
                foreach ($resolved['matched_labels'] as $mLbl) {
                    if (!in_array($mLbl, $attendeeLabels, true)) {
                        $attendeeLabels[] = $mLbl;
                    }
                }

                $groupOrClass = trim((string) ($_POST['group_or_class'] ?? ''));
                if ($groupOrClass === '' || $groupOrClass === 'Allgemein') {
                    if (!empty($selectedClasses)) {
                        $groupOrClass = implode(', ', array_values($selectedClasses));
                    } elseif (!empty($selectedStudentIds)) {
                        $clsSet = [];
                        foreach ($selectedStudentIds as $sid) {
                            $cL = trim((string) ($byId[$sid]['class_label'] ?? ''));
                            if ($cL !== '') {
                                $clsSet[$cL] = $cL;
                            }
                        }
                        $groupOrClass = !empty($clsSet) ? implode(', ', array_keys($clsSet)) : 'Allgemein';
                    } else {
                        $groupOrClass = 'Allgemein';
                    }
                }

                $cbId = 'cb_' . bin2hex(random_bytes(5));
                $db->prepare(
                    "INSERT INTO `stavo_classbook_entries`
                      (`id`, `entry_date`, `slot_label`, `group_or_class`, `room_label`, `author_user`, `mood_tag`, `topic_summary`, `notes`, `follow_up`, `attendees_json`, `student_ids_json`, `visible_to_students`, `visible_to_parents`)
                     VALUES
                      (:id, :d, :slot, :grp, :room, :auth, :mood, :topic, :notes, :follow, :att, :sids, :vis_s, :vis_p)"
                )->execute([
                    ':id' => $cbId,
                    ':d' => $eDate,
                    ':slot' => trim((string) ($_POST['slot_label'] ?? '1. Pause')) ?: '1. Pause',
                    ':grp' => $groupOrClass,
                    ':room' => trim((string) ($_POST['room_label'] ?? 'Schulbereich')) ?: 'Schulbereich',
                    ':auth' => $tUser,
                    ':mood' => trim((string) ($_POST['mood_tag'] ?? 'Ruhig & offen')) ?: 'Ruhig & offen',
                    ':topic' => $topic,
                    ':notes' => trim((string) ($_POST['notes'] ?? '')),
                    ':follow' => trim((string) ($_POST['follow_up'] ?? '')),
                    ':att' => json_encode(array_values(array_unique($attendeeLabels)), JSON_UNESCAPED_UNICODE),
                    ':sids' => json_encode(array_values($selectedStudentIds), JSON_UNESCAPED_UNICODE),
                    ':vis_s' => !empty($_POST['visible_to_students']) ? 1 : 0,
                    ':vis_p' => !empty($_POST['visible_to_parents']) ? 1 : 0,
                ]);
                stavoWriteAuditLog($db, $tUser, 'classbook.create', 'classbook', $cbId, $topic);
                $notices[] = 'Klassenbuch-Eintrag gespeichert & zugeordnet.';
            }
        }
    }
}

$duties = $tUser !== null
    ? $db->query("SELECT * FROM `stavo_break_duty` ORDER BY `duty_date` DESC, `break_slot` ASC, `person_name` ASC LIMIT 30")->fetchAll()
    : [];
$recentClassbook = $tUser !== null
    && (stavoHasPermission($db, $tUser, 'classbook.view_all') || stavoHasPermission($db, $tUser, 'classbook.edit'))
    ? $db->query("SELECT * FROM `stavo_classbook_entries` ORDER BY `entry_date` DESC, `created_at` DESC LIMIT 20")->fetchAll()
    : [];

$homeworkManage = $tUser !== null && stavoHasPermission($db, $tUser, 'homework.manage');
if ($tUser !== null && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_homework') {
    if (!verifyTCsrf()) {
        $errors[] = 'Sicherheitstoken abgelaufen.';
    } elseif (!$homeworkManage) {
        $errors[] = 'Keine Berechtigung zum Erstellen von Hausaufgaben.';
    } else {
        $homeworkClass = is_string($_POST['homework_class'] ?? null) ? trim($_POST['homework_class']) : '';
        $lessonDate = is_string($_POST['homework_date'] ?? null) ? trim($_POST['homework_date']) : '';
        $lessonPeriod = filter_var($_POST['lesson_period'] ?? null, FILTER_VALIDATE_INT);
        $titleRaw = $_POST['homework_title'] ?? null;
        $descriptionRaw = $_POST['homework_description'] ?? '';
        $dueDateRaw = $_POST['due_date'] ?? '';
        $validHomeworkText = is_string($titleRaw) && is_string($descriptionRaw) && is_string($dueDateRaw);
        $homeworkTitle = is_string($titleRaw) ? trim($titleRaw) : '';
        $homeworkDescription = is_string($descriptionRaw) ? trim($descriptionRaw) : '';
        $dueDate = is_string($dueDateRaw) ? trim($dueDateRaw) : '';
        $validLessonDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $lessonDate) === 1;
        if ($validLessonDate) {
            [$lessonYear, $lessonMonth, $lessonDay] = array_map('intval', explode('-', $lessonDate));
            $validLessonDate = checkdate($lessonMonth, $lessonDay, $lessonYear);
        }
        $validDueDate = $dueDate === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate) === 1;
        if ($validDueDate && $dueDate !== '') {
            [$dueYear, $dueMonth, $dueDay] = array_map('intval', explode('-', $dueDate));
            $validDueDate = checkdate($dueMonth, $dueDay, $dueYear);
        }
        if (
            $homeworkClass === ''
            || !$validHomeworkText
            || !$validLessonDate
            || !$validDueDate
            || $lessonPeriod === false
            || $lessonPeriod < 1
            || $lessonPeriod > 9
            || $homeworkTitle === ''
            || mb_strlen($homeworkTitle, 'UTF-8') > 180
            || mb_strlen($homeworkDescription, 'UTF-8') > 10000
            || ($dueDate !== '' && $dueDate < $lessonDate)
        ) {
            $errors[] = 'Bitte Klasse, gültige Stunde und Datum sowie einen Hausaufgabentitel angeben. Das Fälligkeitsdatum darf nicht vor der Unterrichtsstunde liegen.';
        } else {
            $eligibleLessons = teacherHomeworkLessons($db, $tUser, $homeworkClass, $lessonDate);
            $lesson = null;
            foreach ($eligibleLessons as $eligibleLesson) {
                if ((int) $eligibleLesson['period_number'] === $lessonPeriod) {
                    $lesson = $eligibleLesson;
                    break;
                }
            }
            if ($lesson === null) {
                $errors[] = 'Für diese Klasse und Stunde bist du an diesem Datum nicht im Stunden- oder Vertretungsplan zugeteilt.';
            } else {
                $homeworkId = 'hw_' . bin2hex(random_bytes(6));
                $teacherLabel = trim((string) $lesson['teacher']) ?: $tUser;
                $db->prepare(
                    "INSERT INTO `stavo_homework`
                     (`id`, `class_name`, `lesson_date`, `period_number`, `period_count`, `subject`, `teacher_user`, `teacher_label`, `title`, `description`, `due_date`, `created_by`)
                     VALUES (:id, :class_name, :lesson_date, :period_number, :period_count, :subject, :teacher_user, :teacher_label, :title, :description, :due_date, :created_by)"
                )->execute([
                    ':id' => $homeworkId,
                    ':class_name' => $homeworkClass,
                    ':lesson_date' => $lessonDate,
                    ':period_number' => $lessonPeriod,
                    ':period_count' => max(1, min(2, (int) $lesson['period_count'])),
                    ':subject' => (string) $lesson['subject'],
                    ':teacher_user' => $tUser,
                    ':teacher_label' => $teacherLabel,
                    ':title' => $homeworkTitle,
                    ':description' => $homeworkDescription,
                    ':due_date' => $dueDate !== '' ? $dueDate : null,
                    ':created_by' => $tUser,
                ]);
                stavoWriteAuditLog($db, $tUser, 'homework.create', 'homework', $homeworkId, $homeworkClass . ' · ' . (string) $lesson['subject']);
                header('Location: teachers.php?homework_class=' . rawurlencode($homeworkClass) . '&homework_date=' . rawurlencode($lessonDate) . '&homework_status=saved');
                exit;
            }
        }
    }
}

$attendanceManage = $tUser !== null && stavoHasPermission($db, $tUser, 'attendance.manage');
$excusesManage = $tUser !== null && stavoHasPermission($db, $tUser, 'excuses.manage');
$homeworkReview = $tUser !== null && stavoHasPermission($db, $tUser, 'homework.review');
$gradesManage = $tUser !== null
    && stavoHasPermission($db, $tUser, 'grades.manage')
    && stavoHasPermission($db, $tUser, 'students.view');

if ($tUser !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (in_array($action, ['create_assessment', 'update_assessment_visibility', 'save_assessment_grades', 'save_attendance', 'review_homework', 'save_paper_excuse', 'review_excuse'], true)) {
        if (!verifyTCsrf()) {
            $errors[] = 'Sicherheitstoken abgelaufen. Bitte Seite neu laden.';
        } elseif ($action === 'create_assessment') {
            $className = is_string($_POST['class_name'] ?? null) ? trim($_POST['class_name']) : '';
            $subject = is_string($_POST['subject'] ?? null) ? trim($_POST['subject']) : '';
            $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
            $assessmentDate = is_string($_POST['assessment_date'] ?? null) ? trim($_POST['assessment_date']) : '';
            $maxPointsRaw = $_POST['max_points'] ?? '';
            $maxPoints = teacherGradeDecimal($maxPointsRaw);
            $validDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $assessmentDate) === 1;
            if ($validDate) {
                [$year, $month, $day] = array_map('intval', explode('-', $assessmentDate));
                $validDate = checkdate($month, $day, $year);
            }
            $classExistsStmt = $db->prepare(
                "SELECT 1 FROM `stavo_classes` WHERE `class_name` = :defined_class
                 UNION
                 SELECT 1 FROM `stavo_students` WHERE `class_label` = :student_class AND `active` = 1
                 UNION
                 SELECT 1 FROM `stavo_timetable_entries` WHERE `class_name` = :scheduled_class
                 LIMIT 1"
            );
            $classExistsStmt->execute([
                ':defined_class' => $className,
                ':student_class' => $className,
                ':scheduled_class' => $className,
            ]);
            if (
                !$gradesManage
                || !stavoCanManageClassGrades($db, $tUser, $className)
                || mb_strlen($className, 'UTF-8') > 60
                || !$classExistsStmt->fetchColumn()
                || !$validDate
                || $subject === ''
                || mb_strlen($subject, 'UTF-8') > 100
                || $title === ''
                || mb_strlen($title, 'UTF-8') > 180
                || $maxPoints === false
                || ($maxPoints !== null && (float) $maxPoints <= 0)
            ) {
                $errors[] = 'Bitte prüfe deine Berechtigung, Klasse, Fach, Titel, Datum und die maximale Punktzahl.';
            } else {
                $assessmentId = 'assess_' . bin2hex(random_bytes(8));
                $db->prepare(
                    "INSERT INTO `stavo_assessments`
                     (`id`, `class_name`, `subject`, `title`, `assessment_date`, `max_points`,
                      `visible_to_students`, `visible_to_parents`, `created_by`)
                     VALUES (:id, :class_name, :subject, :title, :assessment_date, :max_points,
                      :visible_to_students, :visible_to_parents, :created_by)"
                )->execute([
                    ':id' => $assessmentId,
                    ':class_name' => $className,
                    ':subject' => $subject,
                    ':title' => $title,
                    ':assessment_date' => $assessmentDate,
                    ':max_points' => $maxPoints,
                    ':visible_to_students' => 0,
                    ':visible_to_parents' => 0,
                    ':created_by' => $tUser,
                ]);
                stavoWriteAuditLog($db, $tUser, 'grades.assessment_create', 'assessment', $assessmentId, $className . ' · ' . $subject);
                header('Location: teachers.php?grade_class=' . rawurlencode($className) . '#gradebook');
                exit;
            }
        } elseif ($action === 'update_assessment_visibility') {
            $assessmentId = is_string($_POST['assessment_id'] ?? null) ? trim($_POST['assessment_id']) : '';
            $studentsVisible = $_POST['visible_to_students'] ?? null;
            $parentsVisible = $_POST['visible_to_parents'] ?? null;
            $assessmentStmt = $db->prepare(
                "SELECT `class_name` FROM `stavo_assessments` WHERE `id` = :id LIMIT 1"
            );
            $assessmentStmt->execute([':id' => $assessmentId]);
            $assessment = $assessmentStmt->fetch();
            if (
                !$gradesManage
                || preg_match('/^[A-Za-z0-9_-]{1,40}$/', $assessmentId) !== 1
                || !$assessment
                || !stavoCanManageClassGrades($db, $tUser, (string) $assessment['class_name'])
                || !in_array($studentsVisible, ['0', '1'], true)
                || !in_array($parentsVisible, ['0', '1'], true)
            ) {
                $errors[] = 'Diese Freigabe kann von deinem Konto nicht geändert werden.';
            } else {
                $db->prepare(
                    "UPDATE `stavo_assessments`
                     SET `visible_to_students` = :students_visible, `visible_to_parents` = :parents_visible
                     WHERE `id` = :id"
                )->execute([
                    ':students_visible' => (int) $studentsVisible,
                    ':parents_visible' => (int) $parentsVisible,
                    ':id' => $assessmentId,
                ]);
                $visibilitySummary = 'Schüler:innen ' . ($studentsVisible === '1' ? 'freigegeben' : 'gesperrt')
                    . '; Eltern ' . ($parentsVisible === '1' ? 'freigegeben' : 'gesperrt');
                stavoWriteAuditLog($db, $tUser, 'grades.visibility_update', 'assessment', $assessmentId, $visibilitySummary);
                header('Location: teachers.php?grade_class=' . rawurlencode((string) $assessment['class_name']) . '#gradebook');
                exit;
            }
        } elseif ($action === 'save_assessment_grades') {
            $assessmentId = is_string($_POST['assessment_id'] ?? null) ? trim($_POST['assessment_id']) : '';
            $gradeRows = $_POST['grades'] ?? null;
            $assessmentStmt = $db->prepare(
                "SELECT `class_name`, `max_points` FROM `stavo_assessments` WHERE `id` = :id LIMIT 1"
            );
            $assessmentStmt->execute([':id' => $assessmentId]);
            $assessment = $assessmentStmt->fetch();
            if (
                !$gradesManage
                || preg_match('/^[A-Za-z0-9_-]{1,40}$/', $assessmentId) !== 1
                || !$assessment
                || !stavoCanManageClassGrades($db, $tUser, (string) $assessment['class_name'])
                || !is_array($gradeRows)
            ) {
                $errors[] = 'Diese Prüfung oder Klasse kann von deinem Konto nicht bearbeitet werden.';
            } else {
                $rosterStmt = $db->prepare(
                    "SELECT `id` FROM `stavo_students`
                     WHERE `active` = 1 AND `class_label` = :class_name"
                );
                $rosterStmt->execute([':class_name' => $assessment['class_name']]);
                $rosterIds = array_fill_keys(array_map('strval', $rosterStmt->fetchAll(PDO::FETCH_COLUMN)), true);
                $normalizedRows = [];
                $deleteGradeStudentIds = [];
                foreach ($gradeRows as $studentId => $gradeRow) {
                    if (
                        (!is_string($studentId) && !is_int($studentId))
                        || !isset($rosterIds[$studentId])
                        || !is_array($gradeRow)
                    ) {
                        $errors[] = 'Die Schülerzuordnung dieser Noteneingabe ist ungültig.';
                        break;
                    }
                    $studentId = (string) $studentId;
                    $gradeValueRaw = $gradeRow['grade_value'] ?? '';
                    $feedbackRaw = $gradeRow['feedback'] ?? '';
                    $clearGrade = $gradeRow['delete'] ?? '0';
                    if (
                        !is_string($gradeValueRaw)
                        || !is_string($feedbackRaw)
                        || !in_array($clearGrade, ['0', '1'], true)
                    ) {
                        $errors[] = 'Die Noteneingabe enthält ungültige Werte.';
                        break;
                    }
                    $gradeValue = trim($gradeValueRaw);
                    $points = teacherGradeDecimal($gradeRow['points'] ?? '');
                    $feedback = trim($feedbackRaw);
                    if ($clearGrade === '1') {
                        if ($gradeValue !== '' || $points !== null || $feedback !== '') {
                            $errors[] = 'Zum Löschen eines Eintrags müssen Note, Punkte und Feedback leer sein.';
                            break;
                        }
                        $deleteGradeStudentIds[] = $studentId;
                        continue;
                    }
                    if (
                        mb_strlen($gradeValue, 'UTF-8') > 24
                        || $points === false
                        || mb_strlen($feedback, 'UTF-8') > 2000
                        || ($points !== null && (
                            $assessment['max_points'] === null
                            || (float) $points > (float) $assessment['max_points']
                        ))
                    ) {
                        $errors[] = 'Bitte prüfe Notenwert, Punktzahl und Feedback. Punkte benötigen eine festgelegte Maximalpunktzahl.';
                        break;
                    }
                    if ($gradeValue === '' && $points === null && $feedback === '') {
                        continue;
                    }
                    if ($gradeValue === '' && $points === null) {
                        $errors[] = 'Für Feedback muss mindestens eine Note oder Punktzahl eingetragen werden.';
                        break;
                    }
                    $normalizedRows[] = [
                        'student_id' => $studentId,
                        'grade_value' => $gradeValue,
                        'points' => $points,
                        'feedback' => $feedback,
                    ];
                }
                if ($errors === [] && ($normalizedRows !== [] || $deleteGradeStudentIds !== [])) {
                    $db->beginTransaction();
                    $deleteGradeStmt = $db->prepare(
                        "DELETE FROM `stavo_student_grades`
                         WHERE `assessment_id` = :assessment_id AND `student_id` = :student_id"
                    );
                    foreach ($deleteGradeStudentIds as $studentId) {
                        $deleteGradeStmt->execute([
                            ':assessment_id' => $assessmentId,
                            ':student_id' => $studentId,
                        ]);
                    }
                    $saveGradeStmt = $db->prepare(
                        "INSERT INTO `stavo_student_grades`
                         (`assessment_id`, `student_id`, `grade_value`, `points`, `feedback`, `updated_by`)
                         VALUES (:assessment_id, :student_id, :grade_value, :points, :feedback, :updated_by)
                         ON DUPLICATE KEY UPDATE
                          `grade_value` = VALUES(`grade_value`), `points` = VALUES(`points`),
                          `feedback` = VALUES(`feedback`), `updated_by` = VALUES(`updated_by`)"
                    );
                    foreach ($normalizedRows as $row) {
                        $saveGradeStmt->execute([
                            ':assessment_id' => $assessmentId,
                            ':student_id' => $row['student_id'],
                            ':grade_value' => $row['grade_value'],
                            ':points' => $row['points'],
                            ':feedback' => $row['feedback'],
                            ':updated_by' => $tUser,
                        ]);
                    }
                    $db->commit();
                    stavoWriteAuditLog(
                        $db,
                        $tUser,
                        'grades.save',
                        'assessment',
                        $assessmentId,
                        (count($normalizedRows) + count($deleteGradeStudentIds)) . ' Schüler:innen'
                    );
                    header('Location: teachers.php?grade_class=' . rawurlencode((string) $assessment['class_name']) . '#gradebook');
                    exit;
                }
                if ($errors === [] && $normalizedRows === [] && $deleteGradeStudentIds === []) {
                    $notices[] = 'Es wurden keine Notenänderungen eingegeben.';
                }
            }
        } elseif ($action === 'save_attendance') {
            if (!$attendanceManage) {
                $errors[] = 'Keine Berechtigung zum Erfassen der Anwesenheit.';
            } else {
                $date = is_string($_POST['attendance_date'] ?? null) ? trim($_POST['attendance_date']) : '';
                $className = is_string($_POST['attendance_class'] ?? null) ? trim($_POST['attendance_class']) : '';
                $period = teacherIntegerValue($_POST['attendance_period'] ?? null);
                $attendanceRows = $_POST['attendance'] ?? null;
                $validDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;
                if ($validDate) {
                    [$year, $month, $day] = array_map('intval', explode('-', $date));
                    $validDate = checkdate($month, $day, $year) && $date <= date('Y-m-d');
                }
                $eligiblePeriods = $validDate && $className !== ''
                    ? teacherAssignedLessonPeriods(teacherHomeworkLessons($db, $tUser, $className, $date, true))
                    : [];
                $periodInfo = null;
                foreach ($eligiblePeriods as $eligiblePeriod) {
                    if ((int) $eligiblePeriod['period_number'] === $period) {
                        $periodInfo = $eligiblePeriod;
                        break;
                    }
                }
                if (
                    !$validDate || $className === '' || $period === false || $periodInfo === null
                    || !is_array($attendanceRows)
                ) {
                    $errors[] = 'Bitte wähle ein gültiges vergangenes oder heutiges Unterrichtsdatum, eine dir zugewiesene Klasse und Stunde.';
                } else {
                    $rosterStmt = $db->prepare(
                        "SELECT `id` FROM `stavo_students`
                         WHERE `active` = 1 AND `class_label` = :class_name
                         ORDER BY `id`"
                    );
                    $rosterStmt->execute([':class_name' => $className]);
                    $rosterIds = array_map('strval', $rosterStmt->fetchAll(PDO::FETCH_COLUMN));
                    $normalizedRows = [];
                    foreach ($rosterIds as $studentId) {
                        $row = $attendanceRows[$studentId] ?? null;
                        $status = is_array($row) && is_string($row['status'] ?? null) ? $row['status'] : '';
                        $lateRaw = is_array($row) ? ($row['late_minutes'] ?? '') : '';
                        $lateMinutes = $lateRaw === '' ? 0 : teacherIntegerValue($lateRaw);
                        if (
                            !in_array($status, ['present', 'absent', 'late'], true)
                            || $lateMinutes === false || $lateMinutes < 0 || $lateMinutes > 600
                            || ($status === 'late' && $lateMinutes < 1)
                        ) {
                            $errors[] = 'Bitte für jede:n Schüler:in einen gültigen Anwesenheitsstatus eintragen; bei Verspätung auch die Minuten angeben.';
                            break;
                        }
                        $normalizedRows[] = [
                            'student_id' => $studentId,
                            'status' => $status,
                            'late_minutes' => $status === 'late' ? $lateMinutes : 0,
                            'excuse_required' => $status === 'absent' || ($status === 'late' && $lateMinutes > 20),
                        ];
                    }
                    if ($errors === [] && $rosterIds === []) {
                        $errors[] = 'Für diese Klasse sind keine aktiven Schülerprofile hinterlegt.';
                    }
                    if ($errors === []) {
                        $db->beginTransaction();
                        $saveAttendanceStmt = $db->prepare(
                            "INSERT INTO `stavo_attendance`
                             (`id`, `attendance_date`, `class_name`, `period_number`, `subject`, `teacher_user`,
                              `student_id`, `status`, `late_minutes`, `excuse_required`, `marked_by`)
                             VALUES
                             (:id, :attendance_date, :class_name, :period_number, :subject, :teacher_user,
                              :student_id, :status, :late_minutes, :excuse_required, :marked_by)
                             ON DUPLICATE KEY UPDATE
                              `subject` = VALUES(`subject`), `teacher_user` = VALUES(`teacher_user`),
                              `status` = VALUES(`status`), `late_minutes` = VALUES(`late_minutes`),
                              `excuse_required` = VALUES(`excuse_required`), `marked_by` = VALUES(`marked_by`)"
                        );
                        foreach ($normalizedRows as $row) {
                            $saveAttendanceStmt->execute([
                                ':id' => 'att_' . bin2hex(random_bytes(8)),
                                ':attendance_date' => $date,
                                ':class_name' => $className,
                                ':period_number' => $period,
                                ':subject' => (string) $periodInfo['subject'],
                                ':teacher_user' => $tUser,
                                ':student_id' => $row['student_id'],
                                ':status' => $row['status'],
                                ':late_minutes' => $row['late_minutes'],
                                ':excuse_required' => $row['excuse_required'] ? 1 : 0,
                                ':marked_by' => $tUser,
                            ]);
                        }
                        $db->commit();
                        stavoWriteAuditLog($db, $tUser, 'attendance.save', 'attendance', $className . ':' . $date, 'Stunde ' . $period);
                        header('Location: teachers.php?attendance_saved=1&attendance_date=' . rawurlencode($date) . '&attendance_class=' . rawurlencode($className) . '&attendance_period=' . $period);
                        exit;
                    }
                }
            }
        } elseif ($action === 'review_homework') {
            if (!$homeworkReview) {
                $errors[] = 'Keine Berechtigung zum Kontrollieren von Hausaufgaben.';
            } else {
                $homeworkId = is_string($_POST['homework_id'] ?? null) ? trim($_POST['homework_id']) : '';
                $studentId = is_string($_POST['student_id'] ?? null) ? trim($_POST['student_id']) : '';
                $status = is_string($_POST['review_status'] ?? null) ? trim($_POST['review_status']) : '';
                $homeworkStmt = $db->prepare(
                    "SELECT `class_name`, `lesson_date` FROM `stavo_homework`
                     WHERE `id` = :id AND LOWER(`teacher_user`) = :teacher_user LIMIT 1"
                );
                $homeworkStmt->execute([':id' => $homeworkId, ':teacher_user' => $tUser]);
                $homework = $homeworkStmt->fetch();
                $studentStmt = $db->prepare(
                    "SELECT 1 FROM `stavo_students`
                     WHERE `id` = :student_id AND `class_label` = :class_name AND `active` = 1 LIMIT 1"
                );
                if ($homework) {
                    $studentStmt->execute([':student_id' => $studentId, ':class_name' => $homework['class_name']]);
                }
                if (
                    !$homework || (string) $homework['lesson_date'] >= date('Y-m-d')
                    || !in_array($status, ['present', 'missing'], true)
                    || !$studentStmt->fetchColumn()
                ) {
                    $errors[] = 'Diese Hausaufgabe oder Schülerzuordnung kann nicht kontrolliert werden. Die Kontrolle ist am Folgetag möglich.';
                } else {
                    $db->prepare(
                        "INSERT INTO `stavo_homework_reviews` (`homework_id`, `student_id`, `status`, `reviewed_by`)
                         VALUES (:homework_id, :student_id, :status, :reviewed_by)
                         ON DUPLICATE KEY UPDATE `status` = VALUES(`status`), `reviewed_by` = VALUES(`reviewed_by`), `reviewed_at` = CURRENT_TIMESTAMP"
                    )->execute([
                        ':homework_id' => $homeworkId,
                        ':student_id' => $studentId,
                        ':status' => $status,
                        ':reviewed_by' => $tUser,
                    ]);
                    stavoWriteAuditLog($db, $tUser, 'homework.review', 'homework', $homeworkId, $studentId . ' · ' . $status);
                    header('Location: teachers.php?homework_reviewed=1#homework-review');
                    exit;
                }
            }
        } elseif ($action === 'save_paper_excuse') {
            if (!$excusesManage) {
                $errors[] = 'Keine Berechtigung zum Erfassen einer Papierentschuldigung.';
            } else {
                $studentId = is_string($_POST['student_id'] ?? null) ? trim($_POST['student_id']) : '';
                $startDate = is_string($_POST['start_date'] ?? null) ? trim($_POST['start_date']) : '';
                $endDate = is_string($_POST['end_date'] ?? null) ? trim($_POST['end_date']) : '';
                $allDay = ($_POST['all_day'] ?? '') === '1';
                $periodStart = $allDay ? 1 : teacherIntegerValue($_POST['period_start'] ?? null);
                $periodEnd = $allDay ? 9 : teacherIntegerValue($_POST['period_end'] ?? null);
                $reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
                $validDates = preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) === 1
                    && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) === 1;
                if ($validDates) {
                    [$startYear, $startMonth, $startDay] = array_map('intval', explode('-', $startDate));
                    [$endYear, $endMonth, $endDay] = array_map('intval', explode('-', $endDate));
                    $validDates = checkdate($startMonth, $startDay, $startYear)
                        && checkdate($endMonth, $endDay, $endYear)
                        && $startDate <= $endDate
                        && (strtotime($endDate) - strtotime($startDate)) <= 366 * 86400;
                }
                if (
                    !$validDates || $periodStart === false || $periodEnd === false
                    || $periodStart < 1 || $periodEnd > 9 || $periodStart > $periodEnd
                    || mb_strlen($reason, 'UTF-8') > 2000
                    || !teacherMayManageStudent($db, $tUser, $studentId)
                ) {
                    $errors[] = 'Bitte prüfe Schülerzuordnung, Zeitraum und Stunden der Papierentschuldigung.';
                } else {
                    $excuseId = 'exc_' . bin2hex(random_bytes(8));
                    $db->prepare(
                        "INSERT INTO `stavo_excuses`
                         (`id`, `student_id`, `start_date`, `end_date`, `all_day`, `period_start`, `period_end`,
                          `reason`, `source`, `status`, `submitted_by`, `reviewed_by`, `reviewed_at`)
                         VALUES (:id, :student_id, :start_date, :end_date, :all_day, :period_start, :period_end,
                          :reason, 'paper', 'accepted', :submitted_by, :reviewed_by, CURRENT_TIMESTAMP)"
                    )->execute([
                        ':id' => $excuseId,
                        ':student_id' => $studentId,
                        ':start_date' => $startDate,
                        ':end_date' => $endDate,
                        ':all_day' => $allDay ? 1 : 0,
                        ':period_start' => $allDay ? 1 : $periodStart,
                        ':period_end' => $allDay ? 9 : $periodEnd,
                        ':reason' => $reason,
                        ':submitted_by' => $tUser,
                        ':reviewed_by' => $tUser,
                    ]);
                    stavoWriteAuditLog($db, $tUser, 'excuse.paper_record', 'excuse', $excuseId, $studentId);
                    header('Location: teachers.php?paper_excuse_saved=1#excuses');
                    exit;
                }
            }
        } elseif ($action === 'review_excuse') {
            if (!$excusesManage) {
                $errors[] = 'Keine Berechtigung zum Bearbeiten von Entschuldigungen.';
            } else {
                $excuseId = is_string($_POST['excuse_id'] ?? null) ? trim($_POST['excuse_id']) : '';
                $status = is_string($_POST['excuse_status'] ?? null) ? trim($_POST['excuse_status']) : '';
                $excuseStmt = $db->prepare(
                    "SELECT `student_id` FROM `stavo_excuses` WHERE `id` = :id AND `status` = 'pending' LIMIT 1"
                );
                $excuseStmt->execute([':id' => $excuseId]);
                $studentId = $excuseStmt->fetchColumn();
                if (
                    !is_string($studentId) || !in_array($status, ['accepted', 'rejected'], true)
                    || !teacherMayManageStudent($db, $tUser, $studentId)
                ) {
                    $errors[] = 'Diese offene Entschuldigung kann von deinem Konto nicht bearbeitet werden.';
                } else {
                    $db->prepare(
                        "UPDATE `stavo_excuses`
                         SET `status` = :status, `reviewed_by` = :reviewed_by, `reviewed_at` = CURRENT_TIMESTAMP
                         WHERE `id` = :id AND `status` = 'pending'"
                    )->execute([':status' => $status, ':reviewed_by' => $tUser, ':id' => $excuseId]);
                    stavoWriteAuditLog($db, $tUser, 'excuse.review', 'excuse', $excuseId, $status);
                    header('Location: teachers.php?excuse_reviewed=1#excuses');
                    exit;
                }
            }
        }
    }
}

$attendanceSaved = ($_GET['attendance_saved'] ?? '') === '1';
if ($attendanceSaved) {
    $notices[] = 'Die Anwesenheit wurde für alle Schüler:innen der Stunde gespeichert.';
}
if (($_GET['homework_reviewed'] ?? '') === '1') {
    $notices[] = 'Die Hausaufgabenkontrolle wurde gespeichert.';
}
if (($_GET['paper_excuse_saved'] ?? '') === '1') {
    $notices[] = 'Die Papierentschuldigung wurde als geprüft eingetragen.';
}
if (($_GET['excuse_reviewed'] ?? '') === '1') {
    $notices[] = 'Die Entschuldigung wurde bearbeitet.';
}

$homeworkStatus = is_string($_GET['homework_status'] ?? null) ? $_GET['homework_status'] : '';
if ($homeworkStatus === 'saved') {
    $notices[] = 'Hausaufgabe wurde der Stunde zugeordnet und für die Klasse veröffentlicht.';
}
$homeworkClasses = [];
$homeworkLessons = [];
$myHomework = [];
$homeworkReviewAssignments = [];
$homeworkFilterDate = is_string($_POST['homework_date'] ?? null)
    ? trim($_POST['homework_date'])
    : (is_string($_GET['homework_date'] ?? null) ? trim($_GET['homework_date']) : date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $homeworkFilterDate)) {
    $homeworkFilterDate = date('Y-m-d');
}
[$filterYear, $filterMonth, $filterDay] = array_map('intval', explode('-', $homeworkFilterDate));
if (!checkdate($filterMonth, $filterDay, $filterYear)) {
    $homeworkFilterDate = date('Y-m-d');
}

$homeworkFilterClass = is_string($_POST['homework_class'] ?? null)
    ? trim($_POST['homework_class'])
    : (is_string($_GET['homework_class'] ?? null) ? trim($_GET['homework_class']) : '');
$homeworkTitleValue = is_string($_POST['homework_title'] ?? null) ? trim($_POST['homework_title']) : '';
$homeworkDescriptionValue = is_string($_POST['homework_description'] ?? null) ? trim($_POST['homework_description']) : '';
$homeworkDueDateValue = is_string($_POST['due_date'] ?? null) ? trim($_POST['due_date']) : '';
if ($homeworkManage) {
    $classStmt = $db->prepare(
        "SELECT DISTINCT `class_name` FROM `stavo_timetable_entries`
         WHERE `teacher_user` = :teacher_user
         UNION
         SELECT DISTINCT `class_name` FROM `stavo_substitutions`
         WHERE `teacher_user` = :substitute_user AND `substitute_date` = :substitute_date AND `status` = 'changed'
         ORDER BY `class_name`"
    );
    $classStmt->execute([
        ':teacher_user' => $tUser,
        ':substitute_user' => $tUser,
        ':substitute_date' => $homeworkFilterDate,
    ]);
    $homeworkClasses = $classStmt->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array($homeworkFilterClass, $homeworkClasses, true)) {
        $homeworkFilterClass = (string) ($homeworkClasses[0] ?? '');
    }
    if ($homeworkFilterClass !== '') {
        $homeworkLessons = teacherHomeworkLessons($db, $tUser, $homeworkFilterClass, $homeworkFilterDate);
    }
    $myHomeworkStmt = $db->prepare(
        "SELECT * FROM `stavo_homework`
         WHERE `teacher_user` = :teacher_user
         ORDER BY `lesson_date` DESC, `period_number` DESC, `created_at` DESC
         LIMIT 30"
    );
    $myHomeworkStmt->execute([':teacher_user' => $tUser]);
    $myHomework = $myHomeworkStmt->fetchAll();
}

$attendanceDate = is_string($_POST['attendance_date'] ?? null)
    ? trim($_POST['attendance_date'])
    : (is_string($_GET['attendance_date'] ?? null) ? trim($_GET['attendance_date']) : date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $attendanceDate)) {
    $attendanceDate = date('Y-m-d');
}
[$attendanceYear, $attendanceMonth, $attendanceDay] = array_map('intval', explode('-', $attendanceDate));
if (!checkdate($attendanceMonth, $attendanceDay, $attendanceYear) || $attendanceDate > date('Y-m-d')) {
    $attendanceDate = date('Y-m-d');
}
$attendanceClasses = [];
$attendanceClass = is_string($_POST['attendance_class'] ?? null)
    ? trim($_POST['attendance_class'])
    : (is_string($_GET['attendance_class'] ?? null) ? trim($_GET['attendance_class']) : '');
$attendancePeriods = [];
$attendancePeriod = teacherIntegerValue($_POST['attendance_period'] ?? ($_GET['attendance_period'] ?? null));
$attendanceRoster = [];
$attendanceSavedRows = [];
$attendanceExcuseStatus = [];
$paperExcuseStudents = [];
$pendingExcuses = [];
$homeworkReviewAssignments = [];
if ($tUser !== null && $attendanceManage) {
    $attendanceClassStmt = $db->prepare(
        "SELECT DISTINCT `class_name` FROM `stavo_timetable_entries`
         WHERE LOWER(`teacher_user`) = :teacher_user
         UNION
         SELECT DISTINCT `class_name` FROM `stavo_substitutions`
         WHERE LOWER(`teacher_user`) = :substitute_user
           AND `substitute_date` = :substitute_date AND `status` = 'changed'
         ORDER BY `class_name`"
    );
    $attendanceClassStmt->execute([
        ':teacher_user' => $tUser,
        ':substitute_user' => $tUser,
        ':substitute_date' => $attendanceDate,
    ]);
    $classCandidates = array_map('strval', $attendanceClassStmt->fetchAll(PDO::FETCH_COLUMN));
    $attendanceLessonsByClass = [];
    foreach ($classCandidates as $classCandidate) {
        $candidatePeriods = teacherAssignedLessonPeriods(
            teacherHomeworkLessons($db, $tUser, $classCandidate, $attendanceDate, true)
        );
        if ($candidatePeriods !== []) {
            $attendanceClasses[] = $classCandidate;
            $attendanceLessonsByClass[$classCandidate] = $candidatePeriods;
        }
    }
    if (!in_array($attendanceClass, $attendanceClasses, true)) {
        $attendanceClass = (string) ($attendanceClasses[0] ?? '');
    }
    if ($attendanceClass !== '') {
        $attendancePeriods = $attendanceLessonsByClass[$attendanceClass] ?? [];
    }
    if ($attendancePeriod === false || !in_array((int) $attendancePeriod, array_column($attendancePeriods, 'period_number'), true)) {
        $attendancePeriod = isset($attendancePeriods[0]) ? (int) $attendancePeriods[0]['period_number'] : 0;
    }
    if ($attendanceClass !== '' && $attendancePeriod > 0) {
        $rosterStmt = $db->prepare(
            "SELECT `id`, `display_name` FROM `stavo_students`
             WHERE `active` = 1 AND `class_label` = :class_name
             ORDER BY `display_name`, `id`"
        );
        $rosterStmt->execute([':class_name' => $attendanceClass]);
        $attendanceRoster = $rosterStmt->fetchAll();
        $savedAttendanceStmt = $db->prepare(
            "SELECT `student_id`, `status`, `late_minutes`, `excuse_required`
             FROM `stavo_attendance`
             WHERE `attendance_date` = :attendance_date
               AND `class_name` = :class_name AND `period_number` = :period_number"
        );
        $savedAttendanceStmt->execute([
            ':attendance_date' => $attendanceDate,
            ':class_name' => $attendanceClass,
            ':period_number' => $attendancePeriod,
        ]);
        foreach ($savedAttendanceStmt->fetchAll() as $row) {
            $attendanceSavedRows[(string) $row['student_id']] = $row;
        }
        if ($attendanceRoster !== []) {
            $studentIds = array_map(static fn(array $student): string => (string) $student['id'], $attendanceRoster);
            $placeholders = implode(',', array_fill(0, count($studentIds), '?'));
            $excuseStmt = $db->prepare(
                "SELECT `student_id`, `start_date`, `end_date`, `all_day`, `period_start`, `period_end`, `status`
                 FROM `stavo_excuses`
                 WHERE `student_id` IN ({$placeholders})
                   AND `start_date` <= ? AND `end_date` >= ? AND `status` IN ('pending', 'accepted', 'rejected')"
            );
            $excuseStmt->execute(array_merge($studentIds, [$attendanceDate, $attendanceDate]));
            $priority = ['rejected' => 1, 'pending' => 2, 'accepted' => 3];
            foreach ($excuseStmt->fetchAll() as $excuse) {
                $coversPeriod = (int) $excuse['all_day'] === 1
                    || ((int) $excuse['period_start'] <= $attendancePeriod && (int) $excuse['period_end'] >= $attendancePeriod);
                $studentId = (string) $excuse['student_id'];
                $status = (string) $excuse['status'];
                if ($coversPeriod && (!isset($attendanceExcuseStatus[$studentId])
                    || $priority[$status] > $priority[$attendanceExcuseStatus[$studentId]])) {
                    $attendanceExcuseStatus[$studentId] = $status;
                }
            }
        }
    }
}

if ($tUser !== null && $excusesManage) {
    $paperStudentsStmt = $db->prepare(
        "SELECT DISTINCT s.`id`, s.`display_name`, s.`class_label`
         FROM `stavo_students` s
         WHERE s.`active` = 1 AND (
           EXISTS (
             SELECT 1 FROM `stavo_timetable_entries` t
             WHERE t.`class_name` = s.`class_label` AND LOWER(t.`teacher_user`) = :teacher_schedule
           )
           OR EXISTS (
             SELECT 1 FROM `stavo_substitutions` sub
             WHERE sub.`class_name` = s.`class_label`
               AND LOWER(sub.`teacher_user`) = :teacher_substitution
               AND sub.`substitute_date` BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                   AND DATE_ADD(CURDATE(), INTERVAL 180 DAY)
               AND sub.`status` = 'changed'
           )
         )
         ORDER BY s.`class_label`, s.`display_name`"
    );
    $paperStudentsStmt->execute([
        ':teacher_schedule' => $tUser,
        ':teacher_substitution' => $tUser,
    ]);
    $paperExcuseStudents = $paperStudentsStmt->fetchAll();

    $pendingExcuseStmt = $db->prepare(
        "SELECT e.*, s.`display_name`, s.`class_label`
         FROM `stavo_excuses` e
         INNER JOIN `stavo_students` s ON s.`id` = e.`student_id` AND s.`active` = 1
         WHERE e.`status` = 'pending' AND (
           EXISTS (
             SELECT 1 FROM `stavo_timetable_entries` t
             WHERE t.`class_name` = s.`class_label` AND LOWER(t.`teacher_user`) = :teacher_schedule
           )
           OR EXISTS (
             SELECT 1 FROM `stavo_substitutions` sub
             WHERE sub.`class_name` = s.`class_label`
               AND LOWER(sub.`teacher_user`) = :teacher_substitution
               AND sub.`substitute_date` BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                   AND DATE_ADD(CURDATE(), INTERVAL 180 DAY)
               AND sub.`status` = 'changed'
           )
         )
         ORDER BY e.`start_date`, s.`class_label`, s.`display_name`
         LIMIT 50"
    );
    $pendingExcuseStmt->execute([
        ':teacher_schedule' => $tUser,
        ':teacher_substitution' => $tUser,
    ]);
    $pendingExcuses = $pendingExcuseStmt->fetchAll();
}

if ($tUser !== null && $homeworkReview) {
    $reviewAssignmentsStmt = $db->prepare(
        "SELECT * FROM `stavo_homework`
         WHERE LOWER(`teacher_user`) = :teacher_user AND `lesson_date` < CURDATE()
         ORDER BY `lesson_date` DESC, `period_number` DESC
         LIMIT 12"
    );
    $reviewAssignmentsStmt->execute([':teacher_user' => $tUser]);
    $homeworkReviewAssignments = $reviewAssignmentsStmt->fetchAll();
    foreach ($homeworkReviewAssignments as &$assignment) {
        $reviewRowsStmt = $db->prepare(
            "SELECT s.`id` AS student_id, s.`display_name`, sub.`submitted_at`,
                    review.`status` AS review_status
             FROM `stavo_students` s
             LEFT JOIN `stavo_homework_submissions` sub
               ON sub.`homework_id` = :submission_homework_id AND sub.`student_id` = s.`id`
             LEFT JOIN `stavo_homework_reviews` review
               ON review.`homework_id` = :review_homework_id AND review.`student_id` = s.`id`
             WHERE s.`active` = 1 AND s.`class_label` = :class_name
             ORDER BY s.`display_name`, s.`id`"
        );
        $reviewRowsStmt->execute([
            ':submission_homework_id' => $assignment['id'],
            ':review_homework_id' => $assignment['id'],
            ':class_name' => $assignment['class_name'],
        ]);
        $assignment['students'] = $reviewRowsStmt->fetchAll();
    }
    unset($assignment);
}

$gradeClasses = [];
$gradeAssessments = [];
$gradeClass = is_string($_GET['grade_class'] ?? null) ? trim($_GET['grade_class']) : '';
if ($tUser !== null && $gradesManage) {
    if (stavoHasPermission($db, $tUser, 'system.manage')) {
        $gradeClassStmt = $db->query(
            "SELECT `class_name` FROM `stavo_classes`
             UNION
             SELECT DISTINCT `class_label` AS `class_name` FROM `stavo_students`
             WHERE `active` = 1 AND `class_label` != ''
             ORDER BY `class_name`"
        );
        $gradeClasses = array_map('strval', $gradeClassStmt->fetchAll(PDO::FETCH_COLUMN));
    } else {
        $gradeClassStmt = $db->prepare(
            "SELECT DISTINCT `class_name` FROM `stavo_timetable_entries`
             WHERE LOWER(`teacher_user`) = :teacher_user
             ORDER BY `class_name`"
        );
        $gradeClassStmt->execute([':teacher_user' => $tUser]);
        $gradeClasses = array_map('strval', $gradeClassStmt->fetchAll(PDO::FETCH_COLUMN));
    }
    if (!in_array($gradeClass, $gradeClasses, true)) {
        $gradeClass = (string) ($gradeClasses[0] ?? '');
    }
    if ($gradeClass !== '' && stavoCanManageClassGrades($db, $tUser, $gradeClass)) {
        $assessmentListStmt = $db->prepare(
            "SELECT * FROM `stavo_assessments`
             WHERE `class_name` = :class_name
             ORDER BY `assessment_date` DESC, `created_at` DESC
             LIMIT 20"
        );
        $assessmentListStmt->execute([':class_name' => $gradeClass]);
        $gradeAssessments = $assessmentListStmt->fetchAll();
        $rosterGradesStmt = $db->prepare(
            "SELECT s.`id` AS student_id, s.`display_name`, g.`grade_value`, g.`points`, g.`feedback`
             FROM `stavo_students` s
             LEFT JOIN `stavo_student_grades` g
               ON g.`student_id` = s.`id` AND g.`assessment_id` = :assessment_id
             WHERE s.`active` = 1 AND s.`class_label` = :class_name
             ORDER BY s.`display_name`, s.`id`"
        );
        foreach ($gradeAssessments as &$assessmentRow) {
            $rosterGradesStmt->execute([
                ':assessment_id' => $assessmentRow['id'],
                ':class_name' => $gradeClass,
            ]);
            $assessmentRow['students'] = $rosterGradesStmt->fetchAll();
        }
        unset($assessmentRow);
    }
}

$qForm = $disambiguationPrompt['form_data'] ?? [
    'entry_date' => date('Y-m-d'),
    'slot_label' => '1. Pause',
    'group_or_class' => 'Allgemein',
    'room_label' => 'Schulbereich',
    'mood_tag' => 'Ruhig & offen',
    'topic_summary' => '',
    'notes' => '',
    'follow_up' => '',
    'attendees_csv' => '',
    'selected_student_ids' => [],
    'selected_classes' => [],
    'visible_to_students' => 1,
    'visible_to_parents' => 0,
];
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>STAVO – Lehrkräfte</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .t-field { margin-bottom: 12px; }
    .t-field label { display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 4px; }
    .t-field input, .t-field select, .t-field textarea {
      width: 100%;
      padding: 9px 11px;
      border: 1px solid #d5c7d0;
      border-radius: 10px;
      font-family: inherit;
      font-size: 0.94rem;
      background: #fff;
    }
    .t-alert { padding: 12px 14px; border-radius: 12px; margin-top: 14px; font-weight: 600; }
    .t-alert--ok { background: #eaf7ef; color: #165b33; border: 1px solid #b7e4c7; }
    .t-alert--err { background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7; }
    .t-picker {
      border: 1px solid var(--stavo-line);
      border-radius: 12px;
      padding: 10px;
      background: #fcf9fb;
      max-height: 185px;
      overflow-y: auto;
    }
    .t-picker label {
      display: flex;
      align-items: center;
      gap: 8px;
      padding: 4px 2px;
      font-size: 0.88rem;
      font-weight: 500;
      cursor: pointer;
    }
    .modal-backdrop {
      position: fixed;
      inset: 0;
      z-index: 60;
      background: rgba(24, 10, 28, 0.65);
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 16px;
    }
    .modal-card {
      background: #fff;
      border-radius: 20px;
      max-width: 560px;
      width: 100%;
      max-height: 88dvh;
      overflow-y: auto;
      padding: 22px;
      box-shadow: 0 24px 60px rgba(0, 0, 0, 0.35);
    }
    .t-attendance-row {
      display: grid;
      grid-template-columns: minmax(140px, 1fr) minmax(160px, .8fr) minmax(120px, .5fr);
      gap: 10px;
      align-items: center;
    }
    .t-grade-row {
      display: grid;
      grid-template-columns: minmax(140px, 1fr) minmax(100px, .5fr) minmax(100px, .5fr) minmax(180px, 1.4fr);
      gap: 8px;
      align-items: end;
      border-top: 1px solid rgba(95,65,112,.14);
      padding-top: 10px;
    }
    @media (max-width: 680px) {
      .t-attendance-row { grid-template-columns: 1fr 1fr; }
      .t-attendance-row > strong { grid-column: 1 / -1; }
      .t-grade-row { grid-template-columns: 1fr 1fr; }
      .t-grade-row > strong, .t-grade-row .t-grade-feedback { grid-column: 1 / -1; }
    }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">
      <span class="brand-mark" aria-hidden="true">S</span>
      <span>
        STAVO · Lehrkräfte
        <span class="brand-sub">Unterricht, Anwesenheit &amp; Hausaufgaben</span>
      </span>
    </a>
    <nav aria-label="Navigation">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="handbook.php">Handbuch</a></li>
        <li><a href="stavo_hub.php">Team &amp; Hilfe</a></li>
        <li><a href="display.php?audience=teachers">Lehrer-Monitor</a></li>
        <?php if ($tUser !== null && $gradesManage): ?><li><a href="#gradebook">Leistungsbuch</a></li><?php endif; ?>
        <?php if ($tUser !== null && stavoHasPermission($db, $tUser, 'emergency.view')): ?><li><a href="emergency_display.php">Mitarbeiter-Lagebild</a></li><?php endif; ?>
        <?php if ($tUser !== null): ?><li><a href="profile.php?portal=teacher">Mein Profil &amp; Lehrerausweis</a></li><?php endif; ?>
        <li><a class="nav-pill" href="admin.php">Team-Studio</a></li>
        <?php if ($tUser !== null): ?>
          <li><a href="teachers.php?logout=1">Logout (<?= th($tUser) ?>)</a></li>
        <?php endif; ?>
      </ul>
    </nav>
  </div>
</header>

<main class="container" style="padding-bottom:56px;">
  <?php foreach ($notices as $n): ?>
    <div class="t-alert t-alert--ok"><?= th($n) ?></div>
  <?php endforeach; ?>
  <?php foreach ($errors as $e): ?>
    <div class="t-alert t-alert--err"><?= th($e) ?></div>
  <?php endforeach; ?>

  <?php if ($tUser === null): ?>
    <div class="surface" style="max-width:440px; margin:36px auto;">
      <h1 style="margin:0 0 6px; font-size:1.3rem; color:var(--stavo-plum);">Lehrer- &amp; Team-Login</h1>
      <p style="margin:0 0 16px; color:var(--stavo-muted); font-size:0.92rem;">
        Zugang für Lehrkräfte, Redaktion und Administration.
      </p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
        <input type="hidden" name="action" value="teacher_login">
        <div class="t-field">
          <label for="tu">Benutzername</label>
          <input id="tu" name="username" type="text" required autocomplete="username">
        </div>
        <div class="t-field">
          <label for="tp">Passwort</label>
          <input id="tp" name="password" type="password" required autocomplete="current-password">
        </div>
        <button class="btn" style="width:100%; justify-content:center; background:var(--stavo-wine); color:#fff;" type="submit">Einloggen</button>
      </form>
    </div>
  <?php else: ?>
    <div class="grid-2" style="margin-top:20px;">
      <section class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--stavo-plum);">Schnelleintrag ins Klassenbuch</h2>
        <?php if (!stavoHasPermission($db, $tUser, 'classbook.create')): ?>
          <p style="margin:0; color:var(--stavo-muted);">Du hast keine Berechtigung, Klassenbuch-Einträge anzulegen.</p>
        <?php else: ?>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
          <input type="hidden" name="action" value="quick_classbook">
          <div class="grid-3">
            <div class="t-field">
              <label for="q_date">Datum *</label>
              <input id="q_date" name="entry_date" type="date" required value="<?= th((string) $qForm['entry_date']) ?>">
            </div>
            <div class="t-field">
              <label for="q_slot">Pause</label>
              <input id="q_slot" name="slot_label" type="text" value="<?= th((string) $qForm['slot_label']) ?>">
            </div>
            <div class="t-field">
              <label for="q_grp">Gruppe / Klasse</label>
              <input id="q_grp" name="group_or_class" type="text" value="<?= th((string) $qForm['group_or_class']) ?>">
            </div>
          </div>

          <div class="grid-2">
            <div class="t-field">
              <label>Klassen auswählen</label>
              <div class="t-picker">
                <?php foreach ($allClasses as $cl):
                    $cName = (string) $cl['class_name'];
                ?>
                  <label>
                    <input type="checkbox" name="selected_classes[]" value="<?= th($cName) ?>" <?= in_array($cName, $qForm['selected_classes'] ?? [], true) ? 'checked' : '' ?>>
                    <span>Klasse <?= th($cName) ?></span>
                  </label>
                <?php endforeach; ?>
              </div>
            </div>
            <div class="t-field">
              <label>Schüler*innen auswählen</label>
              <div class="t-picker">
                <?php foreach ($allStudents as $st):
                    $sid = (string) $st['id'];
                ?>
                  <label>
                    <input type="checkbox" name="selected_student_ids[]" value="<?= th($sid) ?>" <?= in_array($sid, $qForm['selected_student_ids'] ?? [], true) ? 'checked' : '' ?>>
                    <span><?= th((string) $st['display_name']) ?> <?= (string) $st['class_label'] !== '' ? '(' . th((string) $st['class_label']) . ')' : '' ?></span>
                  </label>
                <?php endforeach; ?>
              </div>
            </div>
          </div>

          <div class="grid-2">
            <div class="t-field">
              <label for="q_room">Raum</label>
              <input id="q_room" name="room_label" type="text" value="<?= th((string) $qForm['room_label']) ?>">
            </div>
            <div class="t-field">
              <label for="q_mood">Stimmung</label>
              <input id="q_mood" name="mood_tag" type="text" value="<?= th((string) $qForm['mood_tag']) ?>">
            </div>
          </div>
          <div class="t-field">
            <label for="q_att">Name/Kürzel (z. B. felix, felix g, Felix Greis)</label>
            <input id="q_att" name="attendees_csv" type="text" value="<?= th((string) $qForm['attendees_csv']) ?>" placeholder="z. B. felix g oder Felix Greis">
          </div>
          <div class="t-field">
            <label for="q_topic">Thema *</label>
            <input id="q_topic" name="topic_summary" type="text" required value="<?= th((string) $qForm['topic_summary']) ?>">
          </div>
          <div class="t-field">
            <label for="q_notes">Notizen</label>
            <textarea id="q_notes" name="notes" rows="2"><?= th((string) $qForm['notes']) ?></textarea>
          </div>
          <div class="t-field">
            <label for="q_follow">Nachfassen</label>
            <input id="q_follow" name="follow_up" type="text" value="<?= th((string) $qForm['follow_up']) ?>">
          </div>
          <div style="display:flex; gap:16px; flex-wrap:wrap; margin-bottom:14px;">
            <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:0.9rem;">
              <input type="checkbox" name="visible_to_students" <?= !empty($qForm['visible_to_students']) ? 'checked' : '' ?>>
              Für Schüler sichtbar
            </label>
            <label style="display:inline-flex; align-items:center; gap:6px; font-weight:600; font-size:0.9rem;">
              <input type="checkbox" name="visible_to_parents" <?= !empty($qForm['visible_to_parents']) ? 'checked' : '' ?>>
              Für Eltern sichtbar
            </label>
          </div>
          <button class="btn" style="background:var(--stavo-wine); color:#fff;" type="submit">Eintrag speichern</button>
        </form>
        <?php endif; ?>
      </section>

      <section class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--stavo-plum);">Klassen &amp; zuständige Lehrkräfte</h2>
        <?php if (!stavoHasPermission($db, $tUser, 'students.view')): ?>
          <p style="margin:0 0 14px; color:var(--stavo-muted); font-size:0.9rem;">Du hast keine Berechtigung, Klassen- und Schülerdaten anzusehen.</p>
        <?php elseif (empty($allClasses)): ?>
          <p style="margin:0 0 14px; color:var(--stavo-muted); font-size:0.9rem;">Noch keine Klassen hinterlegt.</p>
        <?php else: ?>
          <?php foreach ($allClasses as $cl): ?>
            <div class="event-card">
              <strong>Klasse <?= th((string) $cl['class_name']) ?></strong>
              <div style="font-size:0.86rem; color:var(--stavo-muted);">
                <?php
                $teacherNames = $allClassTeachers[(string) $cl['id']] ?? array_values(array_filter([
                    (string) $cl['teacher_1'],
                    (string) $cl['teacher_2'],
                ], static fn(string $name): bool => $name !== ''));
                ?>
                Zuständige Lehrkräfte: <?= $teacherNames !== [] ? th(implode(' · ', $teacherNames)) : '–' ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>

        <h2 style="margin:18px 0 12px; font-size:1.2rem; color:var(--stavo-plum);">Pausenplan</h2>
        <?php if (empty($duties)): ?>
          <p style="margin:0; color:var(--stavo-muted);">Keine Pausen-Einträge vorhanden.</p>
        <?php else: ?>
          <?php foreach ($duties as $d): ?>
            <div class="event-card">
              <div class="event-top">
                <span class="tag"><?= th((string) $d['break_slot']) ?></span>
                <small style="color:var(--stavo-muted);"><?= th((string) $d['duty_date']) ?></small>
              </div>
              <strong><?= th((string) $d['person_name']) ?></strong>
              <div style="font-size:0.84rem; color:var(--stavo-muted);">
                <?= th((string) $d['person_role']) ?> · <?= th((string) $d['room_or_area']) ?>
              </div>
              <?php if ((string) $d['notes'] !== ''): ?>
                <div style="font-size:0.88rem; margin-top:4px;"><?= th((string) $d['notes']) ?></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>

        <h3 style="margin:18px 0 10px; font-size:1.05rem; color:var(--stavo-plum);">Aktuelle Klassenbuch-Einträge</h3>
        <?php if (empty($recentClassbook)): ?>
          <p style="margin:0; color:var(--stavo-muted); font-size:0.9rem;">Keine Einträge vorhanden.</p>
        <?php else: ?>
          <?php foreach ($recentClassbook as $cb):
              $attList = json_decode((string) ($cb['attendees_json'] ?? '[]'), true);
          ?>
            <div class="event-card">
              <div class="event-top">
                <span class="tag"><?= th((string) $cb['entry_date']) ?> · <?= th((string) $cb['slot_label']) ?></span>
                <small style="color:var(--stavo-muted);"><?= th((string) $cb['author_user']) ?></small>
              </div>
              <strong><?= th((string) $cb['topic_summary']) ?></strong>
              <?php if (is_array($attList) && !empty($attList)): ?>
                <div style="font-size:0.84rem; color:var(--stavo-wine); margin-top:3px;">Zugeordnet: <?= th(implode(', ', array_map('strval', $attList))) ?></div>
              <?php endif; ?>
              <?php if ((string) $cb['notes'] !== ''): ?>
                <div style="font-size:0.88rem; margin-top:4px;"><?= nl2br(th((string) $cb['notes'])) ?></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    </div>
    <?php if ($homeworkManage): ?>
      <section class="surface" style="margin-top:18px;">
        <h2 style="margin:0 0 6px; font-size:1.2rem; color:var(--stavo-plum);">Hausaufgaben zu einer Unterrichtsstunde</h2>
        <p style="margin:0 0 14px; color:var(--stavo-muted); font-size:0.9rem;">
          Es werden nur Klassen und Stunden angezeigt, in denen dein Lehrkraftkonto im Stundenplan zugeordnet ist.
        </p>
        <?php if ($homeworkClasses === []): ?>
          <div class="notice">Dein Konto ist noch keiner Stunde im Wochenplan zugeordnet. Bitte wende dich an die für den Stundenplan zuständige Person.</div>
        <?php else: ?>
          <form method="get" class="grid-3" style="align-items:end; margin-bottom:16px;">
            <div class="t-field">
              <label for="homework_class_filter">Klasse</label>
              <select id="homework_class_filter" name="homework_class">
                <?php foreach ($homeworkClasses as $className): ?>
                  <option value="<?= th((string) $className) ?>" <?= $homeworkFilterClass === $className ? 'selected' : '' ?>><?= th((string) $className) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="t-field">
              <label for="homework_date_filter">Unterrichtsdatum</label>
              <input id="homework_date_filter" name="homework_date" type="date" value="<?= th($homeworkFilterDate) ?>" required>
            </div>
            <div><button class="btn" type="submit">Stunden laden</button></div>
          </form>

          <?php if ($homeworkLessons === []): ?>
            <p style="margin:0 0 16px; color:var(--stavo-muted);">Für diese Klasse ist an diesem Wochentag keine dir zugeordnete Stunde eingetragen.</p>
          <?php else: ?>
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
              <input type="hidden" name="action" value="create_homework">
              <input type="hidden" name="homework_class" value="<?= th($homeworkFilterClass) ?>">
              <input type="hidden" name="homework_date" value="<?= th($homeworkFilterDate) ?>">
              <div class="grid-2">
                <div class="t-field">
                  <label for="homework_lesson_period">Stunde / Fach</label>
                  <select id="homework_lesson_period" name="lesson_period" required>
                    <?php foreach ($homeworkLessons as $lesson):
                        $periodStart = (int) $lesson['period_number'];
                        $periodEnd = $periodStart + (int) $lesson['period_count'] - 1;
                        $periodLabel = $periodEnd > $periodStart
                            ? $periodStart . '.–' . $periodEnd . '. Stunde'
                            : $periodStart . '. Stunde';
                    ?>
                      <option value="<?= $periodStart ?>"><?= th($periodLabel . ' · ' . (string) $lesson['subject']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="t-field">
                  <label for="homework_due_date">Fällig am (optional)</label>
                  <input id="homework_due_date" name="due_date" type="date" min="<?= th($homeworkFilterDate) ?>" value="<?= th($homeworkDueDateValue) ?>">
                </div>
              </div>
              <div class="t-field">
                <label for="homework_title">Titel *</label>
                <input id="homework_title" name="homework_title" type="text" maxlength="180" required value="<?= th($homeworkTitleValue) ?>">
              </div>
              <div class="t-field">
                <label for="homework_description">Aufgabe / Hinweise</label>
                <textarea id="homework_description" name="homework_description" rows="4" maxlength="10000"><?= th($homeworkDescriptionValue) ?></textarea>
              </div>
              <button class="btn" style="background:var(--stavo-wine); color:#fff;" type="submit">Hausaufgabe der Klasse zuweisen</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </section>

      <section class="surface" style="margin-top:18px;">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--stavo-plum);">Zuletzt zugewiesene Hausaufgaben</h2>
        <?php if ($myHomework === []): ?>
          <p style="margin:0; color:var(--stavo-muted);">Du hast noch keine Hausaufgaben zugewiesen.</p>
        <?php else: ?>
          <?php foreach ($myHomework as $homework): ?>
            <article class="event-card">
              <div class="event-top">
                <span class="tag"><?= th((string) $homework['class_name']) ?> · <?= th((string) $homework['subject']) ?></span>
                <small style="color:var(--stavo-muted); font-weight:600;">
                  <?= th((string) $homework['lesson_date']) ?> · <?= (int) $homework['period_number'] ?><?= (int) $homework['period_count'] === 2 ? '.–' . ((int) $homework['period_number'] + 1) . '. Stunde' : '. Stunde' ?>
                </small>
              </div>
              <strong><?= th((string) $homework['title']) ?></strong>
              <?php if ($homework['due_date'] !== null): ?>
                <div style="font-size:0.84rem; color:var(--stavo-muted); margin-top:4px;">Fällig am <?= th((string) $homework['due_date']) ?></div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($homeworkReview): ?>
      <section id="homework-review" class="surface" style="margin-top:18px;">
        <h2 style="margin:0 0 6px; font-size:1.2rem; color:var(--stavo-plum);">Hausaufgaben am Folgetag kontrollieren</h2>
        <p style="margin:0 0 12px; color:var(--stavo-muted); font-size:0.9rem;">Markiere je Schüler:in, ob die Aufgabe vorgelegt wurde oder fehlt. Eingereichte Fotos kannst du hier öffnen.</p>
        <?php if ($homeworkReviewAssignments === []): ?>
          <p style="margin:0; color:var(--stavo-muted);">Es gibt keine älteren Hausaufgaben, die kontrolliert werden können.</p>
        <?php else: ?>
          <?php foreach ($homeworkReviewAssignments as $assignment): ?>
            <article class="event-card">
              <div class="event-top">
                <strong><?= th((string) $assignment['class_name']) ?> · <?= th((string) $assignment['subject']) ?> · <?= th((string) $assignment['title']) ?></strong>
                <small><?= th((string) $assignment['lesson_date']) ?> · <?= (int) $assignment['period_number'] ?>. Stunde</small>
              </div>
              <?php foreach ($assignment['students'] as $studentRow): ?>
                <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;padding:8px 0;border-top:1px solid rgba(95,65,112,.14);">
                  <div>
                    <strong><?= th((string) $studentRow['display_name']) ?></strong>
                    <?php if ($studentRow['submitted_at'] !== null): ?>
                      <div style="font-size:.84rem;color:var(--stavo-muted);">
                        Foto abgegeben: <?= th((string) $studentRow['submitted_at']) ?>
                        · <a href="homework_photo.php?homework_id=<?= rawurlencode((string) $assignment['id']) ?>&amp;student_id=<?= rawurlencode((string) $studentRow['student_id']) ?>" target="_blank" rel="noopener">Foto ansehen</a>
                      </div>
                    <?php else: ?>
                      <div style="font-size:.84rem;color:var(--stavo-muted);">Kein Foto eingereicht</div>
                    <?php endif; ?>
                  </div>
                  <form method="post" style="display:flex;gap:6px;align-items:center;">
                    <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
                    <input type="hidden" name="action" value="review_homework">
                    <input type="hidden" name="homework_id" value="<?= th((string) $assignment['id']) ?>">
                    <input type="hidden" name="student_id" value="<?= th((string) $studentRow['student_id']) ?>">
                    <select name="review_status" aria-label="Hausaufgabenstatus" required>
                      <option value="" <?= $studentRow['review_status'] === null ? 'selected' : '' ?>>Status wählen</option>
                      <option value="present" <?= $studentRow['review_status'] === 'present' ? 'selected' : '' ?>>Vorgelegt</option>
                      <option value="missing" <?= $studentRow['review_status'] === 'missing' ? 'selected' : '' ?>>Fehlt</option>
                    </select>
                    <button class="btn" type="submit">Speichern</button>
                  </form>
                </div>
              <?php endforeach; ?>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($gradesManage): ?>
      <section id="gradebook" class="surface" style="margin-top:18px;">
        <h2 style="margin:0 0 6px;font-size:1.2rem;color:var(--stavo-plum);">Leistungs- &amp; Notenbuch</h2>
        <p style="margin:0 0 14px;color:var(--stavo-muted);font-size:.9rem;">Prüfungen werden für zugewiesene Klassen geführt. Noten und Feedback bleiben privat, bis du sie getrennt für Schüler:innen oder Eltern freigibst.</p>
        <?php if ($gradeClasses === []): ?>
          <p style="margin:0;color:var(--stavo-muted);">Deinem Konto ist keine Klasse im Stundenplan zugewiesen.</p>
        <?php else: ?>
          <form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:16px;">
            <div class="t-field" style="min-width:min(100%,240px);margin:0;">
              <label for="grade_class_filter">Klasse</label>
              <select id="grade_class_filter" name="grade_class">
                <?php foreach ($gradeClasses as $className): ?>
                  <option value="<?= th($className) ?>" <?= $gradeClass === $className ? 'selected' : '' ?>><?= th($className) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <button class="btn" type="submit">Klasse laden</button>
          </form>

          <form method="post" class="event-card" style="margin-bottom:18px;">
            <h3 style="margin:0 0 12px;font-size:1rem;">Prüfung oder Leistungsnachweis anlegen</h3>
            <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
            <input type="hidden" name="action" value="create_assessment">
            <div class="grid-2">
              <div class="t-field">
                <label for="assessment_class">Klasse</label>
                <select id="assessment_class" name="class_name" required>
                  <?php foreach ($gradeClasses as $className): ?>
                    <option value="<?= th($className) ?>" <?= $gradeClass === $className ? 'selected' : '' ?>><?= th($className) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="t-field">
                <label for="assessment_subject">Fach</label>
                <input id="assessment_subject" name="subject" maxlength="100" required>
              </div>
              <div class="t-field">
                <label for="assessment_title">Titel</label>
                <input id="assessment_title" name="title" maxlength="180" required>
              </div>
              <div class="t-field">
                <label for="assessment_date">Datum</label>
                <input id="assessment_date" name="assessment_date" type="date" value="<?= th(date('Y-m-d')) ?>" required>
              </div>
              <div class="t-field">
                <label for="assessment_max_points">Maximalpunktzahl (optional)</label>
                <input id="assessment_max_points" name="max_points" type="number" min="0.01" max="999999.99" step="0.01">
              </div>
            </div>
            <button class="btn" style="background:var(--stavo-wine);color:#fff;" type="submit">Leistungsnachweis anlegen</button>
          </form>

          <?php if ($gradeAssessments === []): ?>
            <p style="margin:0;color:var(--stavo-muted);">Für diese Klasse sind noch keine Leistungsnachweise angelegt.</p>
          <?php else: ?>
            <?php foreach ($gradeAssessments as $assessment): ?>
              <article class="event-card" style="margin-bottom:14px;">
                <div class="event-top">
                  <strong><?= th((string) $assessment['subject']) ?> · <?= th((string) $assessment['title']) ?></strong>
                  <small><?= th((string) $assessment['assessment_date']) ?><?= $assessment['max_points'] !== null ? ' · Max. ' . th((string) $assessment['max_points']) . ' Punkte' : '' ?></small>
                </div>
                <?php if ($assessment['max_points'] === null): ?>
                  <p style="margin:0 0 10px;font-size:.84rem;color:var(--stavo-muted);">Für diese Prüfung ist keine Maximalpunktzahl hinterlegt; Punkteingabe ist daher deaktiviert.</p>
                <?php endif; ?>
                <form method="post" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:12px;">
                  <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
                  <input type="hidden" name="action" value="update_assessment_visibility">
                  <input type="hidden" name="assessment_id" value="<?= th((string) $assessment['id']) ?>">
                  <label><input type="hidden" name="visible_to_students" value="0"><input type="checkbox" name="visible_to_students" value="1" <?= (int) $assessment['visible_to_students'] === 1 ? 'checked' : '' ?>> Für Schüler:innen freigeben</label>
                  <label><input type="hidden" name="visible_to_parents" value="0"><input type="checkbox" name="visible_to_parents" value="1" <?= (int) $assessment['visible_to_parents'] === 1 ? 'checked' : '' ?>> Für Eltern freigeben</label>
                  <button class="btn" type="submit">Freigabe speichern</button>
                </form>
                <?php if ($assessment['students'] === []): ?>
                  <p style="margin:0;color:var(--stavo-muted);">Für diese Klasse sind keine aktiven Schülerprofile hinterlegt.</p>
                <?php else: ?>
                  <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
                    <input type="hidden" name="action" value="save_assessment_grades">
                    <input type="hidden" name="assessment_id" value="<?= th((string) $assessment['id']) ?>">
                    <p style="font-size:.84rem;color:var(--stavo-muted);">Leere Zeilen bleiben unverändert. Zum Entfernen einer Note die Löschoption markieren und die anderen Felder der Zeile leer lassen.</p>
                    <div style="display:grid;gap:10px;">
                      <?php foreach ($assessment['students'] as $studentRow): ?>
                        <?php $studentId = (string) $studentRow['student_id']; ?>
                        <div class="t-grade-row">
                          <strong><?= th((string) $studentRow['display_name']) ?></strong>
                          <div class="t-field" style="margin:0;">
                            <label for="grade_<?= th($studentId) ?>">Note</label>
                            <input id="grade_<?= th($studentId) ?>" name="grades[<?= th($studentId) ?>][grade_value]" maxlength="24" value="<?= th((string) ($studentRow['grade_value'] ?? '')) ?>">
                          </div>
                          <div class="t-field" style="margin:0;">
                            <label for="points_<?= th($studentId) ?>">Punkte</label>
                            <input id="points_<?= th($studentId) ?>" name="grades[<?= th($studentId) ?>][points]" type="number" min="0" max="<?= $assessment['max_points'] !== null ? th((string) $assessment['max_points']) : '999999.99' ?>" step="0.01" value="<?= $studentRow['points'] !== null ? th((string) $studentRow['points']) : '' ?>" <?= $assessment['max_points'] === null ? 'disabled' : '' ?>>
                          </div>
                          <div class="t-field t-grade-feedback" style="margin:0;">
                            <label for="feedback_<?= th($studentId) ?>">Feedback (optional)</label>
                            <textarea id="feedback_<?= th($studentId) ?>" name="grades[<?= th($studentId) ?>][feedback]" maxlength="2000" rows="2"><?= th((string) ($studentRow['feedback'] ?? '')) ?></textarea>
                            <label style="font-weight:400;margin-top:4px;"><input type="hidden" name="grades[<?= th($studentId) ?>][delete]" value="0"><input type="checkbox" name="grades[<?= th($studentId) ?>][delete]" value="1"> Noteneintrag löschen</label>
                          </div>
                        </div>
                      <?php endforeach; ?>
                    </div>
                    <button class="btn" style="margin-top:12px;" type="submit">Noten speichern</button>
                  </form>
                <?php endif; ?>
              </article>
            <?php endforeach; ?>
          <?php endif; ?>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($attendanceManage): ?>
      <section id="attendance" class="surface" style="margin-top:18px;">
        <h2 style="margin:0 0 6px; font-size:1.2rem; color:var(--stavo-plum);">Stundenweise Anwesenheit</h2>
        <p style="margin:0 0 14px;color:var(--stavo-muted);font-size:.9rem;">Erfasse für jede Unterrichtsstunde den Status. Bei Abwesenheit oder mehr als 20 Minuten Verspätung wird eine Entschuldigung benötigt.</p>
        <?php if ($attendanceClasses === []): ?>
          <div class="notice">Deinem Konto ist für dieses Datum keine Klasse im Stunden- oder Vertretungsplan zugeteilt.</div>
        <?php else: ?>
          <form method="get" class="grid-3" style="align-items:end;margin-bottom:14px;">
            <div class="t-field">
              <label for="attendance_date_filter">Datum</label>
              <input id="attendance_date_filter" name="attendance_date" type="date" max="<?= th(date('Y-m-d')) ?>" value="<?= th($attendanceDate) ?>" required>
            </div>
            <div class="t-field">
              <label for="attendance_class_filter">Klasse</label>
              <select id="attendance_class_filter" name="attendance_class">
                <?php foreach ($attendanceClasses as $className): ?>
                  <option value="<?= th($className) ?>" <?= $attendanceClass === $className ? 'selected' : '' ?>><?= th($className) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="t-field">
              <label for="attendance_period_filter">Stunde</label>
              <select id="attendance_period_filter" name="attendance_period">
                <?php foreach ($attendancePeriods as $periodInfo): ?>
                  <option value="<?= (int) $periodInfo['period_number'] ?>" <?= (int) $attendancePeriod === (int) $periodInfo['period_number'] ? 'selected' : '' ?>>
                    <?= (int) $periodInfo['period_number'] ?>. Stunde<?= (string) $periodInfo['subject'] !== '' ? ' · ' . th((string) $periodInfo['subject']) : '' ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div><button class="btn" type="submit">Stunde laden</button></div>
          </form>
          <?php if ($attendanceRoster === []): ?>
            <p style="color:var(--stavo-muted);">Für diese Klasse sind keine aktiven Schülerprofile hinterlegt.</p>
          <?php else: ?>
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
              <input type="hidden" name="action" value="save_attendance">
              <input type="hidden" name="attendance_date" value="<?= th($attendanceDate) ?>">
              <input type="hidden" name="attendance_class" value="<?= th($attendanceClass) ?>">
              <input type="hidden" name="attendance_period" value="<?= (int) $attendancePeriod ?>">
              <div style="display:grid;gap:8px;">
                <?php foreach ($attendanceRoster as $studentRow):
                    $studentId = (string) $studentRow['id'];
                    $savedRow = $attendanceSavedRows[$studentId] ?? [];
                    $postedRow = is_array($_POST['attendance'][$studentId] ?? null) ? $_POST['attendance'][$studentId] : [];
                    $selectedStatus = is_string($postedRow['status'] ?? null)
                        ? $postedRow['status']
                        : (string) ($savedRow['status'] ?? '');
                    $lateMinutesValue = is_string($postedRow['late_minutes'] ?? null)
                        ? $postedRow['late_minutes']
                        : (string) ($savedRow['late_minutes'] ?? '');
                    $excuseState = $attendanceExcuseStatus[$studentId] ?? '';
                    $needsExcuse = (int) ($savedRow['excuse_required'] ?? 0) === 1;
                ?>
                  <div class="event-card t-attendance-row">
                    <strong><?= th((string) $studentRow['display_name']) ?></strong>
                    <select name="attendance[<?= th($studentId) ?>][status]" required aria-label="Anwesenheit für <?= th((string) $studentRow['display_name']) ?>">
                      <option value="">Status wählen</option>
                      <option value="present" <?= $selectedStatus === 'present' ? 'selected' : '' ?>>Da</option>
                      <option value="absent" <?= $selectedStatus === 'absent' ? 'selected' : '' ?>>Nicht da</option>
                      <option value="late" <?= $selectedStatus === 'late' ? 'selected' : '' ?>>Verspätet</option>
                    </select>
                    <label style="font-size:.84rem;">Min. zu spät
                      <input type="number" min="1" max="600" name="attendance[<?= th($studentId) ?>][late_minutes]" value="<?= th($lateMinutesValue) ?>" style="width:76px;">
                    </label>
                    <?php if ($needsExcuse || $excuseState !== ''): ?>
                      <small style="grid-column:1/-1;color:var(--stavo-wine);">
                        <?= $excuseState === 'accepted' ? 'Entschuldigung anerkannt' : ($excuseState === 'pending' ? 'Entschuldigung eingereicht – Prüfung offen' : ($excuseState === 'rejected' ? 'Entschuldigung abgelehnt – bitte klären' : 'Entschuldigung erforderlich')) ?>
                      </small>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
              <button class="btn" style="margin-top:12px;background:var(--stavo-wine);color:#fff;" type="submit">Anwesenheit für diese Stunde speichern</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($excusesManage): ?>
      <section id="excuses" class="surface" style="margin-top:18px;">
        <h2 style="margin:0 0 6px;font-size:1.2rem;color:var(--stavo-plum);">Entschuldigungen</h2>
        <p style="margin:0 0 14px;color:var(--stavo-muted);font-size:.9rem;">Online eingereichte Entschuldigungen prüfen oder eine auf Papier abgegebene Entschuldigung direkt als geprüft eintragen.</p>
        <h3 style="font-size:1rem;">Papierentschuldigung eintragen</h3>
        <?php if ($paperExcuseStudents === []): ?>
          <p style="color:var(--stavo-muted);">Deinem Konto sind keine Schüler:innen aus zugeordneten Klassen hinterlegt.</p>
        <?php else: ?>
          <form method="post" class="grid-3" style="align-items:end;">
            <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
            <input type="hidden" name="action" value="save_paper_excuse">
            <div class="t-field">
              <label for="paper_excuse_student">Schüler:in</label>
              <select id="paper_excuse_student" name="student_id" required>
                <?php foreach ($paperExcuseStudents as $studentRow): ?>
                  <option value="<?= th((string) $studentRow['id']) ?>"><?= th((string) $studentRow['display_name']) ?> · <?= th((string) $studentRow['class_label']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="t-field"><label for="paper_excuse_start">Von Datum</label><input id="paper_excuse_start" name="start_date" type="date" required></div>
            <div class="t-field"><label for="paper_excuse_end">Bis Datum</label><input id="paper_excuse_end" name="end_date" type="date" required></div>
            <div class="t-field"><label for="paper_period_start">Erste Stunde</label><select id="paper_period_start" name="period_start"><?php for ($period = 1; $period <= 9; $period++): ?><option value="<?= $period ?>"><?= $period ?>. Stunde</option><?php endfor; ?></select></div>
            <div class="t-field"><label for="paper_period_end">Letzte Stunde</label><select id="paper_period_end" name="period_end"><?php for ($period = 1; $period <= 9; $period++): ?><option value="<?= $period ?>" <?= $period === 9 ? 'selected' : '' ?>><?= $period ?>. Stunde</option><?php endfor; ?></select></div>
            <label><input type="checkbox" name="all_day" value="1" id="paper_all_day"> Ganzer Tag / ganzer Zeitraum</label>
            <div class="t-field" style="grid-column:1/-1;"><label for="paper_excuse_reason">Hinweis (optional, keine Diagnose nötig)</label><input id="paper_excuse_reason" name="reason" type="text" maxlength="2000"></div>
            <button class="btn" type="submit">Papierentschuldigung erfassen</button>
          </form>
        <?php endif; ?>
        <h3 style="font-size:1rem;margin-top:22px;">Offene Online-Entschuldigungen</h3>
        <?php if ($pendingExcuses === []): ?>
          <p style="color:var(--stavo-muted);">Keine offenen Entschuldigungen für deine zugeordneten Klassen.</p>
        <?php else: ?>
          <?php foreach ($pendingExcuses as $excuse): ?>
            <article class="event-card">
              <div class="event-top"><strong><?= th((string) $excuse['display_name']) ?> · <?= th((string) $excuse['class_label']) ?></strong><small><?= th((string) $excuse['start_date']) ?> bis <?= th((string) $excuse['end_date']) ?></small></div>
              <div><?= (int) $excuse['all_day'] === 1 ? 'Ganzer Tag' : (int) $excuse['period_start'] . '.–' . (int) $excuse['period_end'] . '. Stunde' ?></div>
              <?php if ((string) $excuse['reason'] !== ''): ?><div style="margin-top:4px;"><?= th((string) $excuse['reason']) ?></div><?php endif; ?>
              <div style="font-size:.84rem;color:var(--stavo-muted);">Eingereicht von <?= th((string) $excuse['submitted_by']) ?> · <?= th((string) $excuse['created_at']) ?></div>
              <form method="post" style="display:flex;gap:8px;margin-top:8px;">
                <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
                <input type="hidden" name="action" value="review_excuse">
                <input type="hidden" name="excuse_id" value="<?= th((string) $excuse['id']) ?>">
                <button class="btn" name="excuse_status" value="accepted" type="submit">Anerkennen</button>
                <button class="btn" name="excuse_status" value="rejected" type="submit">Ablehnen</button>
              </form>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
      <script nonce="<?= stavoCspNonce() ?>">
        (function () {
          const toggle = document.getElementById('paper_all_day');
          const start = document.getElementById('paper_period_start');
          const end = document.getElementById('paper_period_end');
          if (!toggle || !start || !end) return;
          function syncPeriods() {
            start.disabled = toggle.checked;
            end.disabled = toggle.checked;
          }
          toggle.addEventListener('change', syncPeriods);
          syncPeriods();
        })();
      </script>
    <?php endif; ?>

  <?php endif; ?>

  <?php if ($disambiguationPrompt !== null && $tUser !== null):
      $qf = $disambiguationPrompt['form_data'];
  ?>
    <div class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="tDisambigTitle">
      <div class="modal-card">
        <span class="tag">Mehrere Treffer gefunden</span>
        <h2 id="tDisambigTitle" style="margin:10px 0 6px; font-size:1.2rem; color:var(--stavo-plum);">Bitte Schüler*in auswählen</h2>
        <p style="margin:0 0 12px; font-size:0.88rem; color:var(--stavo-muted);">
          Zu einer Eingabe gibt es mehrere passende Schüler*innen. Bitte die gewünschte Person auswählen:
        </p>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= th(tCsrfToken()) ?>">
          <input type="hidden" name="action" value="quick_classbook">
          <input type="hidden" name="force_save_ambiguity" value="1">
          <input type="hidden" name="entry_date" value="<?= th((string) $qf['entry_date']) ?>">
          <input type="hidden" name="slot_label" value="<?= th((string) $qf['slot_label']) ?>">
          <input type="hidden" name="group_or_class" value="<?= th((string) $qf['group_or_class']) ?>">
          <input type="hidden" name="room_label" value="<?= th((string) $qf['room_label']) ?>">
          <input type="hidden" name="mood_tag" value="<?= th((string) $qf['mood_tag']) ?>">
          <input type="hidden" name="topic_summary" value="<?= th((string) $qf['topic_summary']) ?>">
          <input type="hidden" name="notes" value="<?= th((string) $qf['notes']) ?>">
          <input type="hidden" name="follow_up" value="<?= th((string) $qf['follow_up']) ?>">
          <input type="hidden" name="attendees_csv" value="<?= th((string) $qf['attendees_csv']) ?>">
          <?php if (!empty($qf['visible_to_students'])): ?><input type="hidden" name="visible_to_students" value="1"><?php endif; ?>
          <?php if (!empty($qf['visible_to_parents'])): ?><input type="hidden" name="visible_to_parents" value="1"><?php endif; ?>
          <?php foreach (($qf['selected_classes'] ?? []) as $sc): ?>
            <input type="hidden" name="selected_classes[]" value="<?= th((string) $sc) ?>">
          <?php endforeach; ?>
          <?php foreach (($qf['selected_student_ids'] ?? []) as $ssid): ?>
            <input type="hidden" name="selected_student_ids[]" value="<?= th((string) $ssid) ?>">
          <?php endforeach; ?>

          <?php foreach ($disambiguationPrompt['ambiguous_groups'] as $grp): ?>
            <div style="border:1px solid var(--stavo-line); border-radius:12px; padding:10px; margin-bottom:10px; background:#fcf9fb;">
              <div style="font-weight:700; margin-bottom:6px;">Eingabe: „<?= th((string) $grp['query']) ?>“</div>
              <?php foreach (($grp['candidates'] ?? []) as $cand): ?>
                <label style="display:flex; align-items:center; gap:8px; padding:4px 0; cursor:pointer;">
                  <input type="checkbox" name="selected_student_ids[]" value="<?= th((string) $cand['id']) ?>" checked>
                  <span><strong><?= th((string) $cand['display_name']) ?></strong> <?= (string) ($cand['class_label'] ?? '') !== '' ? '· Klasse ' . th((string) $cand['class_label']) : '' ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>

          <div style="display:flex; gap:8px; justify-content:flex-end; flex-wrap:wrap;">
            <a class="btn" style="border:1px solid var(--stavo-line); padding:8px 12px;" href="teachers.php">Abbrechen</a>
            <button class="btn" style="background:var(--stavo-wine); color:#fff; padding:8px 14px;" type="submit">Übernehmen &amp; speichern</button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>
</main>
</body>
</html>