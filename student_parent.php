<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();

if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

function sph(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function spCsrfToken(): string
{
    if (empty($_SESSION['sp_csrf_token'])) {
        $_SESSION['sp_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['sp_csrf_token'];
}

function verifySpCsrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(spCsrfToken(), $token);
}

$db = stavoDb();
$errors = [];

if (isset($_GET['logout'])) {
    if (!empty($_SESSION['stavo_sp_user'])) {
        stavoWriteAuditLog($db, (string) $_SESSION['stavo_sp_user'], 'auth.sp_logout', 'session', '', 'Logout Schüler/Eltern');
    }
    unset($_SESSION['stavo_sp_user'], $_SESSION['stavo_sp_role']);
    header('Location: student_parent.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sp_login') {
    if (!verifySpCsrf()) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        $u = strtolower(trim((string) ($_POST['username'] ?? '')));
        $p = (string) ($_POST['password'] ?? '');
        if (!verifyDbCredentials($u, $p)) {
            $errors[] = 'Benutzername oder Passwort ungültig.';
        } else {
            $rStmt = $db->prepare("SELECT `role` FROM `stavo_users` WHERE LOWER(`username`) = :u AND `active` = 1 LIMIT 1");
            $rStmt->execute([':u' => $u]);
            $role = strtolower((string) ($rStmt->fetchColumn() ?? ''));
            session_regenerate_id(true);
            $_SESSION['stavo_sp_user'] = $u;
            $_SESSION['stavo_sp_role'] = $role !== '' ? $role : 'student';
            stavoWriteAuditLog($db, $u, 'auth.sp_login', 'session', $u, 'Login Schüler/Eltern');
            header('Location: student_parent.php');
            exit;
        }
    }
}

$spUser = isset($_SESSION['stavo_sp_user']) && is_string($_SESSION['stavo_sp_user']) && $_SESSION['stavo_sp_user'] !== ''
    ? strtolower(trim($_SESSION['stavo_sp_user']))
    : null;
$spRole = '';
if ($spUser !== null) {
    $accountStmt = $db->prepare("SELECT `role` FROM `stavo_users` WHERE LOWER(`username`) = :u AND `active` = 1 LIMIT 1");
    $accountStmt->execute([':u' => $spUser]);
    $spRole = strtolower((string) ($accountStmt->fetchColumn() ?? ''));
    if ($spRole === '') {
        unset($_SESSION['stavo_sp_user'], $_SESSION['stavo_sp_role']);
        $spUser = null;
    } else {
        $_SESSION['stavo_sp_role'] = $spRole;
    }
}

$students = [];
$classbookEntries = [];
$homeworkEntries = [];
$hasStudentParentAccess = false;
$canViewHomework = false;

if ($spUser !== null) {
    $canViewAllStudents = stavoHasPermission($db, $spUser, 'students.view');
    $canViewClassbook = stavoHasPermission($db, $spUser, 'classbook.view');
    $canViewHomework = stavoHasPermission($db, $spUser, 'homework.view');
    $hasStudentParentAccess = $canViewAllStudents
        || $canViewClassbook
        || $canViewHomework
        || in_array($spRole, ['student', 'parent'], true);

    if ($canViewHomework && $spRole === 'parent') {
        $homeworkStmt = $db->prepare(
            "SELECT DISTINCT h.*
             FROM `stavo_homework` h
             INNER JOIN `stavo_parent_students` ps ON LOWER(ps.parent_username) = :parent_username
             INNER JOIN `stavo_students` s ON s.id = ps.student_id
                 AND s.class_label = h.class_name
             WHERE s.active = 1 AND s.share_with_parents = 1
             ORDER BY h.lesson_date DESC, h.period_number DESC
             LIMIT 100"
        );
        $homeworkStmt->execute([':parent_username' => $spUser]);
        $homeworkEntries = $homeworkStmt->fetchAll();
    } elseif ($canViewHomework && $spRole === 'student') {
        $homeworkStmt = $db->prepare(
            "SELECT DISTINCT h.*
             FROM `stavo_homework` h
             INNER JOIN `stavo_students` s ON LOWER(s.username) = :student_username
                 AND s.class_label = h.class_name
             WHERE s.active = 1
             ORDER BY h.lesson_date DESC, h.period_number DESC
             LIMIT 100"
        );
        $homeworkStmt->execute([':student_username' => $spUser]);
        $homeworkEntries = $homeworkStmt->fetchAll();
    }

    if ($spRole === 'parent' && !$canViewAllStudents) {
        $stStmt = $db->prepare(
            "SELECT s.*, ps.relation_label
             FROM `stavo_parent_students` ps
             INNER JOIN `stavo_students` s ON s.id = ps.student_id
             WHERE LOWER(ps.parent_username) = :u AND s.active = 1 AND s.share_with_parents = 1
             ORDER BY s.display_name ASC"
        );
        $stStmt->execute([':u' => $spUser]);
        $students = $stStmt->fetchAll();

        if ($canViewClassbook) {
            $cbStmt = $db->query(
                "SELECT * FROM `stavo_classbook_entries`
                 WHERE `visible_to_parents` = 1
                 ORDER BY `entry_date` DESC, `created_at` DESC
                 LIMIT 30"
            );
            $classbookEntries = $cbStmt->fetchAll();
        }
    } elseif ($spRole === 'student' && !$canViewAllStudents) {
        $stStmt = $db->prepare(
            "SELECT * FROM `stavo_students`
             WHERE LOWER(`username`) = :u AND `active` = 1"
        );
        $stStmt->execute([':u' => $spUser]);
        $students = $stStmt->fetchAll();

        if ($canViewClassbook) {
            $cbStmt = $db->query(
                "SELECT * FROM `stavo_classbook_entries`
                 WHERE `visible_to_students` = 1
                 ORDER BY `entry_date` DESC, `created_at` DESC
                 LIMIT 30"
            );
            $classbookEntries = $cbStmt->fetchAll();
        }
    } else {
        if ($canViewAllStudents) {
            $students = $db->query("SELECT * FROM `stavo_students` WHERE `active` = 1 ORDER BY `class_label` ASC, `display_name` ASC LIMIT 30")->fetchAll();
        }
        if ($canViewClassbook) {
            $classbookEntries = $db->query("SELECT * FROM `stavo_classbook_entries` ORDER BY `entry_date` DESC, `created_at` DESC LIMIT 30")->fetchAll();
        }
    }
}
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>STAVO – Schüler- &amp; Elternbereich</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .sp-field { margin-bottom: 12px; }
    .sp-field label { display: block; font-weight: 600; font-size: 0.88rem; margin-bottom: 4px; }
    .sp-field input {
      width: 100%;
      padding: 9px 11px;
      border: 1px solid #d5c7d0;
      border-radius: 10px;
      font-family: inherit;
      font-size: 0.94rem;
      background: #fff;
    }
    .sp-err { background: #fdecec; color: #8c1c23; border: 1px solid #f5c2c7; padding: 12px 14px; border-radius: 12px; margin-top: 14px; font-weight: 600; }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">
      <span class="brand-mark" aria-hidden="true">S</span>
      <span>
        STAVO · Schüler &amp; Eltern
        <span class="brand-sub">Freigegebene Klassen- und Schulinfos</span>
      </span>
    </a>
    <nav aria-label="Navigation">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="stavo_hub.php">Hilfe &amp; Hub</a></li>
        <li><a href="teachers.php">Lehrer-Portal</a></li>
        <li><a class="nav-pill" href="admin.php">Team-Studio</a></li>
        <?php if ($spUser !== null): ?>
          <li><a href="student_parent.php?logout=1">Logout (<?= sph($spUser) ?>)</a></li>
        <?php endif; ?>
      </ul>
    </nav>
  </div>
</header>

<main class="container" style="padding-bottom:56px;">
  <?php foreach ($errors as $e): ?>
    <div class="sp-err"><?= sph($e) ?></div>
  <?php endforeach; ?>

  <?php if ($spUser === null): ?>
    <div class="surface" style="max-width:440px; margin:36px auto;">
      <h1 style="margin:0 0 6px; font-size:1.3rem; color:var(--stavo-plum);">Schüler- &amp; Eltern-Login</h1>
      <p style="margin:0 0 16px; color:var(--stavo-muted); font-size:0.92rem;">
        Zugriff auf dein Profil und freigegebene Klassenbuch-Einträge.
      </p>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= sph(spCsrfToken()) ?>">
        <input type="hidden" name="action" value="sp_login">
        <div class="sp-field">
          <label for="sp_u">Benutzername</label>
          <input id="sp_u" name="username" type="text" required autocomplete="username">
        </div>
        <div class="sp-field">
          <label for="sp_p">Passwort</label>
          <input id="sp_p" name="password" type="password" required autocomplete="current-password">
        </div>
        <button class="btn" style="width:100%; justify-content:center; background:var(--stavo-wine); color:#fff;" type="submit">Einloggen</button>
      </form>
    </div>
  <?php else: ?>
    <?php if (!$hasStudentParentAccess): ?>
      <div class="surface" style="margin-top:20px;">Für diesen Bereich hast du keine Berechtigung. Wende dich an die Schuladministration.</div>
    <?php else: ?>
    <div class="grid-2" style="margin-top:20px;">
      <section class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--stavo-plum);">Freigegebene Profile</h2>
        <?php if (empty($students)): ?>
          <p style="margin:0; color:var(--stavo-muted);">Keine freigegebenen Profile für diesen Account hinterlegt.</p>
        <?php else: ?>
          <?php foreach ($students as $st): ?>
            <div class="event-card">
              <div class="event-top">
                <span class="tag"><?= sph((string) $st['group_tag']) ?></span>
                <?php if ((string) $st['class_label'] !== ''): ?>
                  <small style="color:var(--stavo-muted);">Klasse <?= sph((string) $st['class_label']) ?></small>
                <?php endif; ?>
              </div>
              <strong><?= sph((string) $st['display_name']) ?></strong>
              <?php if (!empty($st['relation_label'])): ?>
                <div style="font-size:0.84rem; color:var(--stavo-muted);">Bezug: <?= sph((string) $st['relation_label']) ?></div>
              <?php endif; ?>
              <?php if ((string) $st['support_note'] !== ''): ?>
                <p style="margin:6px 0 0; font-size:0.92rem;"><?= nl2br(sph((string) $st['support_note'])) ?></p>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>

      <section class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--stavo-plum);">Freigegebene Klassenbuch-Einträge</h2>
        <?php if (empty($classbookEntries)): ?>
          <p style="margin:0; color:var(--stavo-muted);">Keine freigegebenen Einträge vorhanden.</p>
        <?php else: ?>
          <?php foreach ($classbookEntries as $cb): ?>
            <article class="event-card">
              <div class="event-top">
                <span class="tag"><?= sph((string) $cb['entry_date']) ?> · <?= sph((string) $cb['slot_label']) ?></span>
                <small style="color:var(--stavo-muted);"><?= sph((string) $cb['mood_tag']) ?></small>
              </div>
              <h3 style="margin:0 0 4px; font-size:1.05rem;"><?= sph((string) $cb['topic_summary']) ?></h3>
              <div style="font-size:0.84rem; color:var(--stavo-muted); margin-bottom:4px;">
                <?= sph((string) $cb['group_or_class']) ?> · <?= sph((string) $cb['room_label']) ?>
              </div>
              <?php if ((string) $cb['notes'] !== ''): ?>
                <p style="margin:0; font-size:0.92rem;"><?= nl2br(sph((string) $cb['notes'])) ?></p>
              <?php endif; ?>
              <?php if ((string) $cb['follow_up'] !== ''): ?>
                <div style="font-size:0.86rem; color:var(--stavo-wine); margin-top:6px;">
                  <strong>Nachfassen:</strong> <?= sph((string) $cb['follow_up']) ?>
                </div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    </div>
    <?php if ($canViewHomework && in_array($spRole, ['student', 'parent'], true)): ?>
      <section class="surface" style="margin-top:18px;">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--stavo-plum);">Hausaufgaben deiner Klasse</h2>
        <?php if ($homeworkEntries === []): ?>
          <p style="margin:0; color:var(--stavo-muted);">Für deine freigegebenen Klassen sind noch keine Hausaufgaben eingetragen.</p>
        <?php else: ?>
          <?php foreach ($homeworkEntries as $homework): ?>
            <article class="event-card">
              <div class="event-top">
                <span class="tag">Klasse <?= sph((string) $homework['class_name']) ?> · <?= sph((string) $homework['subject']) ?></span>
                <small style="color:var(--stavo-muted); font-weight:600;">
                  <?= sph((string) $homework['lesson_date']) ?> · <?= (int) $homework['period_number'] ?><?= (int) $homework['period_count'] === 2 ? '.–' . ((int) $homework['period_number'] + 1) . '. Stunde' : '. Stunde' ?>
                </small>
              </div>
              <h3 style="margin:0 0 4px; font-size:1.05rem;"><?= sph((string) $homework['title']) ?></h3>
              <?php if ((string) $homework['teacher_label'] !== ''): ?>
                <div style="font-size:0.84rem; color:var(--stavo-muted);">Lehrkraft: <?= sph((string) $homework['teacher_label']) ?></div>
              <?php endif; ?>
              <?php if ($homework['due_date'] !== null): ?>
                <div style="font-size:0.84rem; color:var(--stavo-wine); font-weight:600;">Fällig am <?= sph((string) $homework['due_date']) ?></div>
              <?php endif; ?>
              <?php if ((string) $homework['description'] !== ''): ?>
                <p style="margin:8px 0 0;"><?= nl2br(sph((string) $homework['description'])) ?></p>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    <?php endif; ?>
    <?php endif; ?>
  <?php endif; ?>
</main>
</body>
</html>