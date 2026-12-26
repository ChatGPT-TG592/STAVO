<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();
$csrfToken = mosaicCsrfToken('mosaic_admin_csrf');

if (isset($_GET['logout'])) {
    $actor = (string) ($_SESSION['mosaic_db_user'] ?? '');
    if ($actor !== '') {
        mosaicWriteAuditLog($db, $actor, 'auth.logout', 'session', $actor, 'Logout Admin');
    }
    mosaicDestroySessionCompletely();
    header('Location: admin.php');
    exit;
}

$loginError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['admin_action'] ?? '') === 'login') {
    if (!mosaicVerifyCsrf('mosaic_admin_csrf')) {
        $loginError = 'Sicherheitstoken ungültig.';
    } else {
        $u = strtolower(trim((string) ($_POST['username'] ?? '')));
        $p = (string) ($_POST['password'] ?? '');
        if (verifyDbCredentials($u, $p)) {
            session_regenerate_id(true);
            $_SESSION['mosaic_db_user'] = $u;
            mosaicWriteAuditLog($db, $u, 'auth.login', 'session', $u, 'Login Admin');
            header('Location: admin.php');
            exit;
        }
        $loginError = 'Benutzername oder Passwort ist falsch.';
    }
}

$currentUser = strtolower(trim((string) ($_SESSION['mosaic_db_user'] ?? '')));
$userRow = null;
if ($currentUser !== '') {
    $uStmt = $db->prepare("SELECT `id`, `username`, `role`, `active` FROM `mosaic_users` WHERE LOWER(`username`) = :u LIMIT 1");
    $uStmt->execute([':u' => $currentUser]);
    $found = $uStmt->fetch();
    if ($found && (int) ($found['active'] ?? 0) === 1) {
        $userRow = $found;
    } else {
        $currentUser = '';
    }
}

$notice = '';
$error = '';
$disambiguation = null;

$allStudents = $userRow !== null
    ? $db->query("SELECT * FROM `mosaic_students` ORDER BY `class_label` ASC, `display_name` ASC")->fetchAll()
    : [];
$allClasses = $userRow !== null
    ? $db->query("SELECT * FROM `mosaic_classes` ORDER BY `sort_order` ASC, `class_name` ASC")->fetchAll()
    : [];

if ($userRow !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['admin_action'] ?? '');
    if (!mosaicVerifyCsrf('mosaic_admin_csrf')) {
        $error = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        try {
            if ($action === 'save_settings') {
                $settings = mosaicGetMetaJson($db, 'settings', []);
                $settings['site_title'] = trim((string) ($_POST['site_title'] ?? 'Mosaic – Safe Space')) ?: 'Mosaic – Safe Space';
                $settings['school_line'] = trim((string) ($_POST['school_line'] ?? ''));
                $settings['hero_eyebrow'] = trim((string) ($_POST['hero_eyebrow'] ?? ''));
                $settings['hero_title'] = trim((string) ($_POST['hero_title'] ?? ''));
                $settings['hero_lead'] = trim((string) ($_POST['hero_lead'] ?? ''));
                mosaicSetMetaJson($db, 'settings', $settings);

                $ann = mosaicGetMetaJson($db, 'announcement', []);
                $ann['enabled'] = !empty($_POST['ann_enabled']);
                $ann['title'] = trim((string) ($_POST['ann_title'] ?? ''));
                $ann['text'] = trim((string) ($_POST['ann_text'] ?? ''));
                mosaicSetMetaJson($db, 'announcement', $ann);

                mosaicWriteAuditLog($db, $currentUser, 'settings.update', 'meta', 'settings', 'Einstellungen gespeichert');
                $notice = 'Einstellungen gespeichert.';
            } elseif ($action === 'add_event') {
                $title = trim((string) ($_POST['title'] ?? ''));
                $evDate = trim((string) ($_POST['event_date'] ?? ''));
                if ($title === '' || !mosaicIsValidIsoDate($evDate)) {
                    throw new RuntimeException('Bitte Titel und gültiges Datum angeben.');
                }
                $evId = 'ev_' . bin2hex(random_bytes(5));
                $db->prepare(
                    "INSERT INTO `mosaic_events` (`id`, `title`, `event_date`, `start_time`, `end_time`, `location`, `category`, `description`)
                     VALUES (:id, :t, :d, :st, :et, :loc, :cat, :desc)"
                )->execute([
                    ':id' => $evId,
                    ':t' => $title,
                    ':d' => $evDate,
                    ':st' => trim((string) ($_POST['start_time'] ?? '')),
                    ':et' => trim((string) ($_POST['end_time'] ?? '')),
                    ':loc' => trim((string) ($_POST['location'] ?? '')),
                    ':cat' => trim((string) ($_POST['category'] ?? 'Offener Treff')) ?: 'Offener Treff',
                    ':desc' => trim((string) ($_POST['description'] ?? '')),
                ]);
                mosaicWriteAuditLog($db, $currentUser, 'event.create', 'event', $evId, $title);
                $notice = 'Termin angelegt.';
            } elseif ($action === 'delete_event') {
                $evId = trim((string) ($_POST['event_id'] ?? ''));
                if (!mosaicIsValidId($evId)) {
                    throw new RuntimeException('Ungültige Termin-ID.');
                }
                $db->prepare("DELETE FROM `mosaic_events` WHERE `id` = :id")->execute([':id' => $evId]);
                mosaicWriteAuditLog($db, $currentUser, 'event.delete', 'event', $evId, 'Termin gelöscht');
                $notice = 'Termin gelöscht.';
            } elseif ($action === 'add_slide') {
                $sTitle = trim((string) ($_POST['title'] ?? ''));
                if ($sTitle === '') {
                    throw new RuntimeException('Bitte einen Folientitel angeben.');
                }
                $sId = 'sld_' . bin2hex(random_bytes(5));
                $db->prepare(
                    "INSERT INTO `mosaic_slides` (`id`, `sort_order`, `title`, `badge`, `body`, `image_url`, `duration_sec`, `audience`, `visible`)
                     VALUES (:id, :ord, :t, :b, :body, :img, :dur, :aud, 1)"
                )->execute([
                    ':id' => $sId,
                    ':ord' => (int) ($_POST['sort_order'] ?? 10),
                    ':t' => $sTitle,
                    ':b' => trim((string) ($_POST['badge'] ?? 'Info')) ?: 'Info',
                    ':body' => trim((string) ($_POST['body'] ?? '')),
                    ':img' => trim((string) ($_POST['image_url'] ?? 'assets/mosaic-banner.png')),
                    ':dur' => max(4, min(120, (int) ($_POST['duration_sec'] ?? 12))),
                    ':aud' => in_array((string) ($_POST['audience'] ?? 'both'), ['both', 'students', 'parents', 'teachers'], true)
                        ? (string) $_POST['audience'] : 'both',
                ]);
                mosaicWriteAuditLog($db, $currentUser, 'slide.create', 'slide', $sId, $sTitle);
                $notice = 'Display-Folie angelegt.';
            } elseif ($action === 'delete_slide') {
                $sId = trim((string) ($_POST['slide_id'] ?? ''));
                if (!mosaicIsValidId($sId)) {
                    throw new RuntimeException('Ungültige Folien-ID.');
                }
                $db->prepare("DELETE FROM `mosaic_slides` WHERE `id` = :id")->execute([':id' => $sId]);
                mosaicWriteAuditLog($db, $currentUser, 'slide.delete', 'slide', $sId, 'Folie gelöscht');
                $notice = 'Display-Folie gelöscht.';
            } elseif ($action === 'add_class') {
                $cName = trim((string) ($_POST['class_name'] ?? ''));
                if ($cName === '') {
                    throw new RuntimeException('Bitte einen Klassennamen angeben.');
                }
                $cId = 'cls_' . bin2hex(random_bytes(5));
                $db->prepare(
                    "INSERT INTO `mosaic_classes` (`id`, `class_name`, `grade_label`, `teacher_1`, `teacher_2`, `notes`, `sort_order`)
                     VALUES (:id, :n, :g, :t1, :t2, :notes, :ord)"
                )->execute([
                    ':id' => $cId,
                    ':n' => $cName,
                    ':g' => trim((string) ($_POST['grade_label'] ?? '')),
                    ':t1' => trim((string) ($_POST['teacher_1'] ?? '')),
                    ':t2' => trim((string) ($_POST['teacher_2'] ?? '')),
                    ':notes' => trim((string) ($_POST['notes'] ?? '')),
                    ':ord' => (int) ($_POST['sort_order'] ?? 10),
                ]);
                mosaicWriteAuditLog($db, $currentUser, 'class.create', 'class', $cId, $cName);
                $notice = 'Klasse gespeichert.';
            } elseif ($action === 'add_student') {
                $fn = trim((string) ($_POST['first_name'] ?? ''));
                $ln = trim((string) ($_POST['last_name'] ?? ''));
                $dn = trim($fn . ' ' . $ln);
                if ($dn === '') {
                    throw new RuntimeException('Bitte Vor- oder Nachnamen angeben.');
                }
                $stId = 'stu_' . bin2hex(random_bytes(5));
                $db->prepare(
                    "INSERT INTO `mosaic_students` (`id`, `first_name`, `last_name`, `display_name`, `class_label`, `group_tag`, `support_note`, `share_with_parents`, `active`)
                     VALUES (:id, :fn, :ln, :dn, :cls, :grp, :note, :share, 1)"
                )->execute([
                    ':id' => $stId,
                    ':fn' => $fn,
                    ':ln' => $ln,
                    ':dn' => $dn,
                    ':cls' => trim((string) ($_POST['class_label'] ?? '')),
                    ':grp' => trim((string) ($_POST['group_tag'] ?? 'Offener Raum')) ?: 'Offener Raum',
                    ':note' => trim((string) ($_POST['support_note'] ?? '')),
                    ':share' => !empty($_POST['share_with_parents']) ? 1 : 0,
                ]);
                mosaicWriteAuditLog($db, $currentUser, 'student.create', 'student', $stId, $dn);
                $notice = 'Schülerprofil angelegt.';
            } elseif ($action === 'add_classbook') {
                $res = mosaicProcessClassbookSubmission($db, $currentUser, $_POST, $allStudents);
                if (!empty($res['ok'])) {
                    $notice = (string) ($res['notice'] ?? 'Eintrag gespeichert.');
                } elseif (!empty($res['disambiguation'])) {
                    $disambiguation = $res['disambiguation'];
                } else {
                    $error = (string) ($res['error'] ?? 'Fehler beim Speichern.');
                }
            } elseif ($action === 'add_user') {
                if (($userRow['role'] ?? '') !== 'admin') {
                    throw new RuntimeException('Nur Administratoren dürfen Benutzer anlegen.');
                }
                $newUser = strtolower(trim((string) ($_POST['new_username'] ?? '')));
                $newPass = (string) ($_POST['new_password'] ?? '');
                $newRole = in_array((string) ($_POST['new_role'] ?? 'editor'), ['admin', 'editor', 'teacher', 'student', 'parent'], true)
                    ? (string) $_POST['new_role'] : 'editor';
                if (!preg_match('/^[a-z0-9_.-]{2,64}$/', $newUser) || strlen($newPass) < 8) {
                    throw new RuntimeException('Ungültiger Benutzername oder Passwort kürzer als 8 Zeichen.');
                }
                $db->prepare(
                    "INSERT INTO `mosaic_users` (`username`, `password_hash`, `role`, `active`)
                     VALUES (:u, :h, :r, 1)"
                )->execute([
                    ':u' => $newUser,
                    ':h' => password_hash($newPass, PASSWORD_DEFAULT),
                    ':r' => $newRole,
                ]);
                mosaicWriteAuditLog($db, $currentUser, 'user.create', 'user', $newUser, 'Rolle: ' . $newRole);
                $notice = 'Benutzerkonto angelegt.';
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$settings = mosaicGetMetaJson($db, 'settings', []);
$ann = mosaicGetMetaJson($db, 'announcement', []);
$events = $userRow !== null ? $db->query("SELECT * FROM `mosaic_events` ORDER BY `event_date` ASC, `start_time` ASC")->fetchAll() : [];
$slides = $userRow !== null ? $db->query("SELECT * FROM `mosaic_slides` ORDER BY `sort_order` ASC, `id` ASC")->fetchAll() : [];
$allStudents = $userRow !== null ? $db->query("SELECT * FROM `mosaic_students` WHERE `active` = 1 ORDER BY `class_label` ASC, `display_name` ASC")->fetchAll() : [];
$allClasses = $userRow !== null ? $db->query("SELECT * FROM `mosaic_classes` ORDER BY `sort_order` ASC, `class_name` ASC")->fetchAll() : [];
$classbookEntries = $userRow !== null ? $db->query("SELECT * FROM `mosaic_classbook_entries` ORDER BY `entry_date` DESC, `created_at` DESC LIMIT 25")->fetchAll() : [];
$usersList = $userRow !== null ? $db->query("SELECT `id`, `username`, `role`, `active`, `created_at` FROM `mosaic_users` ORDER BY `username` ASC")->fetchAll() : [];

$esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic Verwaltung</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="index.php">
        <img src="assets/mosaic-badge.png" alt="Mosaic Logo">
        <div>
          <div class="brand-name">Mosaic Verwaltung</div>
          <div class="brand-sub">v<?= $esc(MOSAIC_APP_VERSION) ?> · Schema v<?= mosaicGetSchemaVersion($db) ?></div>
        </div>
      </a>
      <nav class="nav-links">
        <a class="btn" href="index.php">Startseite</a>
        <a class="btn" href="display.php">Display</a>
        <a class="btn" href="mosaic_hub.php">Hub</a>
        <a class="btn" href="teachers.php">Lehrkräfte</a>
        <?php if ($userRow !== null): ?>
          <a class="btn" href="?logout=1">Logout (<?= $esc($currentUser) ?>)</a>
        <?php endif; ?>
      </nav>
    </div>
  </header>

  <main class="container" style="padding-top:24px; padding-bottom:36px;">
    <?php if ($userRow === null): ?>
      <section class="surface" style="max-width:420px; margin:24px auto;">
        <span class="tag">Verwaltung</span>
        <h1 style="margin:8px 0 12px; color:var(--mosaic-plum); font-size:1.3rem;">Anmeldung erforderlich</h1>
        <?php if ($loginError !== ''): ?><div class="alert-err"><?= $esc($loginError) ?></div><?php endif; ?>
        <form method="post" class="stack-form">
          <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
          <input type="hidden" name="admin_action" value="login">
          <label>Benutzername <input type="text" name="username" required autocomplete="username"></label>
          <label>Passwort <input type="password" name="password" required autocomplete="current-password"></label>
          <button class="btn btn-primary" type="submit">Anmelden</button>
        </form>
      </section>
    <?php else: ?>
      <?php if ($notice !== ''): ?><div class="alert-ok"><?= $esc($notice) ?></div><?php endif; ?>
      <?php if ($error !== ''): ?><div class="alert-err"><?= $esc($error) ?></div><?php endif; ?>

      <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(340px, 1fr)); gap:20px; align-items:start;">
        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum);">Startseite &amp; Mitteilung</h2>
          <form method="post" class="stack-form">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
            <input type="hidden" name="admin_action" value="save_settings">
            <label>Seitentitel <input type="text" name="site_title" value="<?= $esc((string) ($settings['site_title'] ?? '')) ?>"></label>
            <label>Schulzeile <input type="text" name="school_line" value="<?= $esc((string) ($settings['school_line'] ?? '')) ?>"></label>
            <label>Hero-Eyebrow <input type="text" name="hero_eyebrow" value="<?= $esc((string) ($settings['hero_eyebrow'] ?? '')) ?>"></label>
            <label>Hero-Titel <input type="text" name="hero_title" value="<?= $esc((string) ($settings['hero_title'] ?? '')) ?>"></label>
            <label>Hero-Einleitung <textarea name="hero_lead" rows="3"><?= $esc((string) ($settings['hero_lead'] ?? '')) ?></textarea></label>
            <label style="display:flex; gap:8px; align-items:center; font-weight:500;">
              <input type="checkbox" name="ann_enabled" value="1" <?= !empty($ann['enabled']) ? 'checked' : '' ?>>
              Mitteilungsbanner aktivieren
            </label>
            <label>Banner-Titel <input type="text" name="ann_title" value="<?= $esc((string) ($ann['title'] ?? '')) ?>"></label>
            <label>Banner-Text <textarea name="ann_text" rows="2"><?= $esc((string) ($ann['text'] ?? '')) ?></textarea></label>
            <button class="btn btn-primary" type="submit">Einstellungen speichern</button>
          </form>
        </section>

        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum);">Termine verwalten</h2>
          <form method="post" class="stack-form" style="margin-bottom:14px;">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
            <input type="hidden" name="admin_action" value="add_event">
            <input type="text" name="title" placeholder="Termintitel" required>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
              <input type="date" name="event_date" value="<?= $esc(date('Y-m-d')) ?>" required>
              <input type="text" name="category" value="Offener Treff" placeholder="Kategorie">
            </div>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
              <input type="text" name="start_time" placeholder="Startzeit (z. B. 13:00)">
              <input type="text" name="location" placeholder="Ort (z. B. Mosaic-Raum)">
            </div>
            <textarea name="description" rows="2" placeholder="Beschreibung"></textarea>
            <button class="btn btn-primary" type="submit">Termin hinzufügen</button>
          </form>

          <div style="display:grid; gap:8px;">
            <?php foreach ($events as $ev): ?>
              <div style="border:1px solid var(--mosaic-line); border-radius:10px; padding:9px; display:flex; justify-content:space-between; align-items:center; gap:8px; font-size:0.86rem;">
                <div>
                  <strong><?= $esc((string) $ev['event_date']) ?></strong>: <?= $esc((string) $ev['title']) ?>
                </div>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
                  <input type="hidden" name="admin_action" value="delete_event">
                  <input type="hidden" name="event_id" value="<?= $esc((string) $ev['id']) ?>">
                  <button class="btn" type="submit">Löschen</button>
                </form>
              </div>
            <?php endforeach; ?>
          </div>
        </section>

        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum);">Display-Folien</h2>
          <form method="post" class="stack-form" style="margin-bottom:14px;">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
            <input type="hidden" name="admin_action" value="add_slide">
            <input type="text" name="title" placeholder="Folientitel" required>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
              <input type="text" name="badge" value="Info" placeholder="Badge">
              <select name="audience">
                <option value="both">Alle</option>
                <option value="students">Schüler/innen</option>
                <option value="parents">Eltern</option>
                <option value="teachers">Lehrkräfte</option>
              </select>
            </div>
            <textarea name="body" rows="2" placeholder="Inhaltstext"></textarea>
            <button class="btn btn-primary" type="submit">Folie hinzufügen</button>
          </form>

          <div style="display:grid; gap:8px;">
            <?php foreach ($slides as $sl): ?>
              <div style="border:1px solid var(--mosaic-line); border-radius:10px; padding:9px; display:flex; justify-content:space-between; align-items:center; gap:8px; font-size:0.86rem;">
                <div><strong><?= $esc((string) $sl['title']) ?></strong> (<?= $esc((string) $sl['audience']) ?>)</div>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
                  <input type="hidden" name="admin_action" value="delete_slide">
                  <input type="hidden" name="slide_id" value="<?= $esc((string) $sl['id']) ?>">
                  <button class="btn" type="submit">Löschen</button>
                </form>
              </div>
            <?php endforeach; ?>
          </div>
        </section>

        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum);">Klassen &amp; Schülerprofile</h2>
          <form method="post" class="stack-form" style="margin-bottom:14px;">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
            <input type="hidden" name="admin_action" value="add_class">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
              <input type="text" name="class_name" placeholder="Klasse (z. B. 7a)" required>
              <input type="text" name="teacher_1" placeholder="Klassenleitung">
            </div>
            <button class="btn" type="submit">Klasse anlegen</button>
          </form>

          <form method="post" class="stack-form" style="margin-bottom:14px;">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
            <input type="hidden" name="admin_action" value="add_student">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
              <input type="text" name="first_name" placeholder="Vorname" required>
              <input type="text" name="last_name" placeholder="Nachname" required>
            </div>
            <input type="text" name="class_label" placeholder="Klasse (z. B. 7a)">
            <button class="btn btn-primary" type="submit">Schülerprofil anlegen</button>
          </form>

          <div style="font-size:0.85rem; color:var(--mosaic-muted);">
            Klassen: <?= count($allClasses) ?> · Aktive Schülerprofile: <?= count($allStudents) ?>
          </div>
        </section>

        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum);">Klassenbuch (Admin)</h2>
          <?php $fd = $disambiguation['form_data'] ?? []; ?>
          <form method="post" class="stack-form" style="margin-bottom:14px;">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
            <input type="hidden" name="admin_action" value="add_classbook">
            <input type="date" name="entry_date" value="<?= $esc((string) ($fd['entry_date'] ?? date('Y-m-d'))) ?>" required>
            <input type="text" name="topic_summary" value="<?= $esc((string) ($fd['topic_summary'] ?? '')) ?>" placeholder="Thema" required>
            <input type="text" name="attendees_csv" value="<?= $esc((string) ($fd['attendees_csv'] ?? '')) ?>" placeholder="Teilnehmende / Namen (kommagetrennt)">
            <textarea name="notes" rows="2" placeholder="Notizen"><?= $esc((string) ($fd['notes'] ?? '')) ?></textarea>
            <label style="display:flex; gap:8px; align-items:center; font-weight:500;">
              <input type="checkbox" name="visible_to_students" value="1" <?= !empty($fd['visible_to_students']) ? 'checked' : '' ?>>
              Für Schüler/innen sichtbar
            </label>
            <label style="display:flex; gap:8px; align-items:center; font-weight:500;">
              <input type="checkbox" name="visible_to_parents" value="1" <?= !empty($fd['visible_to_parents']) ? 'checked' : '' ?>>
              Für Eltern sichtbar
            </label>
            <?php if ($disambiguation !== null && !empty($disambiguation['ambiguous_groups'])): ?>
              <div style="border:1px solid #e0a800; background:#fff8e1; border-radius:10px; padding:10px;">
                <strong>Mehrdeutige Namen erkannt:</strong>
                <?php foreach ($disambiguation['ambiguous_groups'] as $grp): ?>
                  <div style="font-size:0.84rem; margin-top:4px;">
                    „<?= $esc((string) $grp['query']) ?>“:
                    <?php foreach ($grp['candidates'] as $cand): ?>
                      <label style="display:inline-flex; gap:4px; margin-right:10px; font-weight:500;">
                        <input type="checkbox" name="selected_student_ids[]" value="<?= $esc((string) $cand['id']) ?>">
                        <?= $esc((string) $cand['display_name']) ?>
                      </label>
                    <?php endforeach; ?>
                  </div>
                <?php endforeach; ?>
                <button class="btn btn-primary" style="margin-top:8px;" type="submit" name="force_save_ambiguity" value="1">
                  Auswahl übernehmen &amp; speichern
                </button>
              </div>
            <?php else: ?>
              <button class="btn btn-primary" type="submit">Klassenbuch-Eintrag speichern</button>
            <?php endif; ?>
          </form>

          <div style="display:grid; gap:6px; font-size:0.85rem;">
            <?php foreach (array_slice($classbookEntries, 0, 8) as $cb): ?>
              <div style="border:1px solid var(--mosaic-line); border-radius:8px; padding:8px;">
                <strong><?= $esc((string) $cb['entry_date']) ?></strong>: <?= $esc((string) $cb['topic_summary']) ?>
              </div>
            <?php endforeach; ?>
          </div>
        </section>

        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum);">Benutzerkonten</h2>
          <?php if (($userRow['role'] ?? '') === 'admin'): ?>
            <form method="post" class="stack-form" style="margin-bottom:14px;">
              <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
              <input type="hidden" name="admin_action" value="add_user">
              <input type="text" name="new_username" placeholder="Neuer Benutzername" required>
              <input type="password" name="new_password" placeholder="Passwort (mind. 8 Zeichen)" required minlength="8">
              <select name="new_role">
                <option value="editor">Editor</option>
                <option value="teacher">Lehrkraft</option>
                <option value="admin">Admin</option>
              </select>
              <button class="btn btn-primary" type="submit">Nutzer anlegen</button>
            </form>
          <?php endif; ?>

          <div style="display:grid; gap:6px; font-size:0.85rem;">
            <?php foreach ($usersList as $uItem): ?>
              <div style="border:1px solid var(--mosaic-line); border-radius:8px; padding:8px; display:flex; justify-content:space-between;">
                <span><strong><?= $esc((string) $uItem['username']) ?></strong></span>
                <span class="badge"><?= $esc((string) $uItem['role']) ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>
  </main>

  <?= mosaicRenderAutoSyncScript('api_sync.php', 15000, false) ?>
</body>
</html>