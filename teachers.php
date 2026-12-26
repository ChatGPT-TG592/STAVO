<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();
$csrfToken = mosaicCsrfToken('mosaic_teachers_csrf');

$loginError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['teacher_action'] ?? '') === 'login') {
    if (!mosaicVerifyCsrf('mosaic_teachers_csrf')) {
        $loginError = 'Sicherheitstoken ungültig.';
    } else {
        $u = strtolower(trim((string) ($_POST['username'] ?? '')));
        $p = (string) ($_POST['password'] ?? '');
        if (verifyDbCredentials($u, $p)) {
            session_regenerate_id(true);
            $_SESSION['mosaic_db_user'] = $u;
            mosaicWriteAuditLog($db, $u, 'auth.login', 'session', $u, 'Login Lehrkräfte-Ansicht');
            header('Location: teachers.php');
            exit;
        }
        $loginError = 'Zugangsdaten ungültig.';
    }
}

$currentUser = strtolower(trim((string) ($_SESSION['mosaic_db_user'] ?? '')));
$isAuthed = false;
if ($currentUser !== '') {
    $uStmt = $db->prepare("SELECT `active` FROM `mosaic_users` WHERE LOWER(`username`) = :u LIMIT 1");
    $uStmt->execute([':u' => $currentUser]);
    if ((int) $uStmt->fetchColumn() === 1) {
        $isAuthed = true;
    }
}

$notice = '';
$error = '';
$disambiguation = null;

$students = $isAuthed
    ? $db->query("SELECT * FROM `mosaic_students` WHERE `active` = 1 ORDER BY `class_label` ASC, `display_name` ASC")->fetchAll()
    : [];

if ($isAuthed && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['teacher_action'] ?? '') === 'quick_classbook') {
    if (!mosaicVerifyCsrf('mosaic_teachers_csrf')) {
        $error = 'Sicherheitstoken ungültig.';
    } else {
        $res = mosaicProcessClassbookSubmission($db, $currentUser, $_POST, $students);
        if (!empty($res['ok'])) {
            $notice = (string) ($res['notice'] ?? 'Gespeichert.');
        } elseif (!empty($res['disambiguation'])) {
            $disambiguation = $res['disambiguation'];
        } else {
            $error = (string) ($res['error'] ?? 'Fehler beim Speichern.');
        }
    }
}

$entries = $isAuthed
    ? $db->query("SELECT * FROM `mosaic_classbook_entries` ORDER BY `entry_date` DESC, `created_at` DESC LIMIT 30")->fetchAll()
    : [];

$esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic · Lehrkräfte</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="index.php">
        <img src="assets/mosaic-badge.png" alt="Mosaic Logo">
        <div>
          <div class="brand-name">Mosaic · Lehrkräfte</div>
          <div class="brand-sub">Safe-Space-Klassenbuch &amp; Rückmeldungen</div>
        </div>
      </a>
      <nav class="nav-links">
        <a class="btn" href="index.php">Startseite</a>
        <a class="btn" href="mosaic_hub.php">Team-Hub</a>
        <a class="btn btn-primary" href="admin.php">Verwaltung</a>
      </nav>
    </div>
  </header>

  <main class="container" style="padding-top:24px; padding-bottom:36px;">
    <?php if (!$isAuthed): ?>
      <section class="surface" style="max-width:420px; margin:24px auto;">
        <h1 style="margin:0 0 12px; color:var(--mosaic-plum); font-size:1.3rem;">Lehrkräfte-Login</h1>
        <?php if ($loginError !== ''): ?><div class="alert-err"><?= $esc($loginError) ?></div><?php endif; ?>
        <form method="post" class="stack-form">
          <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
          <input type="hidden" name="teacher_action" value="login">
          <label>Benutzername <input type="text" name="username" required></label>
          <label>Passwort <input type="password" name="password" required></label>
          <button class="btn btn-primary" type="submit">Anmelden</button>
        </form>
      </section>
    <?php else: ?>
      <?php if ($notice !== ''): ?><div class="alert-ok"><?= $esc($notice) ?></div><?php endif; ?>
      <?php if ($error !== ''): ?><div class="alert-err"><?= $esc($error) ?></div><?php endif; ?>

      <div style="display:grid; grid-template-columns:minmax(320px, 1fr) minmax(340px, 1.3fr); gap:20px; align-items:start;">
        <section class="surface">
          <h1 style="margin:0 0 10px; color:var(--mosaic-plum); font-size:1.25rem;">Neuer Klassenbuch-Eintrag</h1>
          <?php $fd = $disambiguation['form_data'] ?? []; ?>
          <form method="post" class="stack-form">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
            <input type="hidden" name="teacher_action" value="quick_classbook">
            <label>Datum <input type="date" name="entry_date" value="<?= $esc((string) ($fd['entry_date'] ?? date('Y-m-d'))) ?>" required></label>
            <label>Zeitfenster <input type="text" name="slot_label" value="<?= $esc((string) ($fd['slot_label'] ?? '1. Pause')) ?>"></label>
            <label>Gruppe / Klasse <input type="text" name="group_or_class" value="<?= $esc((string) ($fd['group_or_class'] ?? 'Safe Space')) ?>"></label>
            <label>Stimmung <input type="text" name="mood_tag" value="<?= $esc((string) ($fd['mood_tag'] ?? 'Ruhig & offen')) ?>"></label>
            <label>Thema <input type="text" name="topic_summary" value="<?= $esc((string) ($fd['topic_summary'] ?? '')) ?>" required></label>
            <label>Namen / Kürzel (kommagetrennt)
              <input type="text" name="attendees_csv" value="<?= $esc((string) ($fd['attendees_csv'] ?? '')) ?>" placeholder="z. B. Max M., Anna">
            </label>
            <label>Notizen <textarea name="notes" rows="3"><?= $esc((string) ($fd['notes'] ?? '')) ?></textarea></label>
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
              <button class="btn btn-primary" type="submit">Eintrag speichern</button>
            <?php endif; ?>
          </form>
        </section>

        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum); font-size:1.2rem;">Aktuelle Einträge</h2>
          <div style="display:grid; gap:10px;">
            <?php foreach ($entries as $en): ?>
              <article style="border:1px solid var(--mosaic-line); border-radius:12px; padding:12px;">
                <div style="display:flex; justify-content:space-between; gap:8px;">
                  <strong><?= $esc((string) $en['topic_summary']) ?></strong>
                  <span class="badge"><?= $esc((string) $en['entry_date']) ?></span>
                </div>
                <div style="font-size:0.82rem; color:var(--mosaic-muted); margin-top:4px;">
                  <?= $esc((string) $en['group_or_class']) ?> · <?= $esc((string) $en['slot_label']) ?> · Von <?= $esc((string) $en['author_user']) ?>
                </div>
                <?php if (trim((string) ($en['notes'] ?? '')) !== ''): ?>
                  <p style="margin:8px 0 0; font-size:0.9rem;"><?= nl2br($esc((string) $en['notes'])) ?></p>
                <?php endif; ?>
              </article>
            <?php endforeach; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>
  </main>

  <?= mosaicRenderAutoSyncScript('api_sync.php', 15000, false) ?>
</body>
</html>