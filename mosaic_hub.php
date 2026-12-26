<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();
$csrfToken = mosaicCsrfToken('mosaic_hub_csrf');

if (isset($_GET['logout'])) {
    $actor = (string) ($_SESSION['mosaic_db_user'] ?? '');
    if ($actor !== '') {
        mosaicWriteAuditLog($db, $actor, 'auth.logout', 'session', $actor, 'Logout im Hub');
    }
    mosaicDestroySessionCompletely();
    header('Location: mosaic_hub.php');
    exit;
}

$loginError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['hub_action'] ?? '') === 'login') {
    if (!mosaicVerifyCsrf('mosaic_hub_csrf')) {
        $loginError = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        $u = strtolower(trim((string) ($_POST['username'] ?? '')));
        $p = (string) ($_POST['password'] ?? '');
        if (verifyDbCredentials($u, $p)) {
            session_regenerate_id(true);
            $_SESSION['mosaic_db_user'] = $u;
            mosaicWriteAuditLog($db, $u, 'auth.login', 'session', $u, 'Login im Hub');
            header('Location: mosaic_hub.php');
            exit;
        }
        $loginError = 'Anmeldung fehlgeschlagen. Bitte Zugangsdaten prüfen.';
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

if ($userRow !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['hub_action'] ?? '');
    if (!mosaicVerifyCsrf('mosaic_hub_csrf')) {
        $error = 'Ungültiges CSRF-Token.';
    } else {
        try {
            if ($action === 'add_task') {
                $title = trim((string) ($_POST['title'] ?? ''));
                if ($title === '') {
                    throw new RuntimeException('Bitte einen Aufgabentitel angeben.');
                }
                $due = trim((string) ($_POST['due_date'] ?? ''));
                $dueVal = mosaicIsValidIsoDate($due) ? $due : null;
                $prio = in_array((string) ($_POST['priority'] ?? 'normal'), ['low', 'normal', 'high'], true)
                    ? (string) $_POST['priority'] : 'normal';
                $id = 'tsk_' . bin2hex(random_bytes(5));
                $db->prepare(
                    "INSERT INTO `mosaic_tasks` (`id`, `title`, `project_area`, `priority`, `status`, `assignee_user`, `due_date`, `description`)
                     VALUES (:id, :t, :area, :prio, 'open', :ass, :due, :desc)"
                )->execute([
                    ':id' => $id,
                    ':t' => $title,
                    ':area' => trim((string) ($_POST['project_area'] ?? 'Safe Space')) ?: 'Safe Space',
                    ':prio' => $prio,
                    ':ass' => strtolower(trim((string) ($_POST['assignee_user'] ?? $currentUser))),
                    ':due' => $dueVal,
                    ':desc' => trim((string) ($_POST['description'] ?? '')),
                ]);
                mosaicWriteAuditLog($db, $currentUser, 'task.create', 'task', $id, $title);
                $notice = 'Aufgabe gespeichert.';
            } elseif ($action === 'toggle_task') {
                $tid = trim((string) ($_POST['task_id'] ?? ''));
                $newStatus = in_array((string) ($_POST['status'] ?? ''), ['open', 'in_progress', 'done'], true)
                    ? (string) $_POST['status'] : 'done';
                if (!mosaicIsValidId($tid)) {
                    throw new RuntimeException('Ungültige Aufgaben-ID.');
                }
                $db->prepare("UPDATE `mosaic_tasks` SET `status` = :st WHERE `id` = :id")
                    ->execute([':st' => $newStatus, ':id' => $tid]);
                mosaicWriteAuditLog($db, $currentUser, 'task.status', 'task', $tid, $newStatus);
                $notice = 'Aufgabenstatus aktualisiert.';
            } elseif ($action === 'send_message') {
                $to = strtolower(trim((string) ($_POST['recipient_user'] ?? '')));
                $subj = trim((string) ($_POST['subject'] ?? ''));
                $body = trim((string) ($_POST['body'] ?? ''));
                if ($to === '' || $subj === '' || $body === '') {
                    throw new RuntimeException('Bitte Empfänger, Betreff und Nachricht ausfüllen.');
                }
                $msgId = 'msg_' . bin2hex(random_bytes(5));
                $db->prepare(
                    "INSERT INTO `mosaic_messages` (`id`, `sender_user`, `recipient_user`, `subject`, `body`)
                     VALUES (:id, :s, :r, :subj, :b)"
                )->execute([
                    ':id' => $msgId,
                    ':s' => $currentUser,
                    ':r' => $to,
                    ':subj' => $subj,
                    ':b' => $body,
                ]);
                mosaicWriteAuditLog($db, $currentUser, 'message.send', 'message', $msgId, 'An: ' . $to);
                $notice = 'Nachricht gesendet.';
            } elseif ($action === 'add_room_booking') {
                $roomId = trim((string) ($_POST['room_id'] ?? ''));
                $bDate = trim((string) ($_POST['booking_date'] ?? date('Y-m-d')));
                $startT = trim((string) ($_POST['start_time'] ?? '08:00'));
                $endT = trim((string) ($_POST['end_time'] ?? '09:00'));
                $purpose = trim((string) ($_POST['purpose'] ?? ''));
                if ($roomId === '' || !mosaicIsValidIsoDate($bDate) || $purpose === '') {
                    throw new RuntimeException('Bitte Raum, gültiges Datum und Zweck angeben.');
                }
                $bkId = 'bk_' . bin2hex(random_bytes(5));
                $db->prepare(
                    "INSERT INTO `mosaic_room_bookings` (`id`, `room_id`, `booking_date`, `start_time`, `end_time`, `purpose`, `booked_by`)
                     VALUES (:id, :rid, :d, :st, :et, :p, :by)"
                )->execute([
                    ':id' => $bkId,
                    ':rid' => $roomId,
                    ':d' => $bDate,
                    ':st' => $startT,
                    ':et' => $endT,
                    ':p' => $purpose,
                    ':by' => $currentUser,
                ]);
                mosaicWriteAuditLog($db, $currentUser, 'room.book', 'booking', $bkId, $purpose);
                $notice = 'Raumbuchung eingetragen.';
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$tasks = $userRow !== null ? $db->query("SELECT * FROM `mosaic_tasks` ORDER BY `status` ASC, `due_date` ASC LIMIT 30")->fetchAll() : [];
$inbox = [];
if ($userRow !== null) {
    $mStmt = $db->prepare(
        "SELECT * FROM `mosaic_messages`
         WHERE LOWER(`recipient_user`) = :r OR LOWER(`sender_user`) = :s
         ORDER BY `created_at` DESC LIMIT 20"
    );
    $mStmt->execute([
        ':r' => $currentUser,
        ':s' => $currentUser,
    ]);
    $inbox = $mStmt->fetchAll();
}
$rooms = $userRow !== null ? $db->query("SELECT * FROM `mosaic_rooms` WHERE `active` = 1 ORDER BY `name` ASC")->fetchAll() : [];
$bookings = $userRow !== null ? $db->query("SELECT * FROM `mosaic_room_bookings` ORDER BY `booking_date` DESC, `start_time` DESC LIMIT 20")->fetchAll() : [];
$resources = $userRow !== null ? $db->query("SELECT * FROM `mosaic_resources` WHERE `published` = 1 ORDER BY `category` ASC, `title` ASC LIMIT 30")->fetchAll() : [];
$supportReqs = $userRow !== null ? $db->query("SELECT * FROM `mosaic_support_requests` ORDER BY `created_at` DESC LIMIT 20")->fetchAll() : [];

$esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic Hub</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="index.php">
        <img src="assets/mosaic-badge.png" alt="Mosaic Logo">
        <div>
          <div class="brand-name">Mosaic Hub</div>
          <div class="brand-sub">Team · Aufgaben · Nachrichten · Räume</div>
        </div>
      </a>
      <nav class="nav-links">
        <a class="btn" href="index.php">Startseite</a>
        <a class="btn" href="display.php">Display</a>
        <a class="btn" href="student_parent.php">Schüler / Eltern</a>
        <a class="btn" href="teachers.php">Lehrkräfte</a>
        <a class="btn btn-primary" href="admin.php">Verwaltung</a>
        <?php if ($userRow !== null): ?>
          <a class="btn" href="?logout=1">Logout (<?= $esc($currentUser) ?>)</a>
        <?php endif; ?>
      </nav>
    </div>
  </header>

  <main class="container" style="padding-top:24px; padding-bottom:36px;">
    <?php if ($userRow === null): ?>
      <section class="surface" style="max-width:440px; margin:24px auto;">
        <span class="tag">Team-Anmeldung</span>
        <h1 style="margin:8px 0 12px; color:var(--mosaic-plum); font-size:1.35rem;">Im Mosaic Hub anmelden</h1>
        <?php if ($loginError !== ''): ?>
          <div class="alert-err"><?= $esc($loginError) ?></div>
        <?php endif; ?>
        <form method="post" class="stack-form">
          <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
          <input type="hidden" name="hub_action" value="login">
          <label>Benutzername
            <input type="text" name="username" required autocomplete="username">
          </label>
          <label>Passwort
            <input type="password" name="password" required autocomplete="current-password">
          </label>
          <button class="btn btn-primary" type="submit">Anmelden</button>
        </form>
      </section>
    <?php else: ?>
      <?php if ($notice !== ''): ?><div class="alert-ok"><?= $esc($notice) ?></div><?php endif; ?>
      <?php if ($error !== ''): ?><div class="alert-err"><?= $esc($error) ?></div><?php endif; ?>

      <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:20px;">
        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum);">Aufgaben</h2>
          <form method="post" class="stack-form" style="margin-bottom:14px;">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
            <input type="hidden" name="hub_action" value="add_task">
            <input type="text" name="title" placeholder="Neue Aufgabe..." required>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
              <input type="text" name="project_area" value="Safe Space" placeholder="Bereich">
              <input type="date" name="due_date">
            </div>
            <select name="priority">
              <option value="normal">Priorität: Normal</option>
              <option value="high">Priorität: Hoch</option>
              <option value="low">Priorität: Niedrig</option>
            </select>
            <textarea name="description" rows="2" placeholder="Details..."></textarea>
            <button class="btn btn-primary" type="submit">Aufgabe anlegen</button>
          </form>

          <div style="display:grid; gap:8px;">
            <?php foreach ($tasks as $t): ?>
              <div style="border:1px solid var(--mosaic-line); border-radius:10px; padding:10px; display:flex; justify-content:space-between; align-items:center; gap:8px;">
                <div>
                  <strong><?= $esc((string) $t['title']) ?></strong>
                  <div style="font-size:0.8rem; color:var(--mosaic-muted);">
                    Status: <?= $esc((string) $t['status']) ?> · Prio: <?= $esc((string) $t['priority']) ?>
                    <?php if (!empty($t['due_date'])): ?> · Fällig: <?= $esc((string) $t['due_date']) ?><?php endif; ?>
                  </div>
                </div>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
                  <input type="hidden" name="hub_action" value="toggle_task">
                  <input type="hidden" name="task_id" value="<?= $esc((string) $t['id']) ?>">
                  <input type="hidden" name="status" value="<?= ($t['status'] ?? '') === 'done' ? 'open' : 'done' ?>">
                  <button class="btn" type="submit"><?= ($t['status'] ?? '') === 'done' ? 'Wieder öffnen' : 'Erledigt' ?></button>
                </form>
              </div>
            <?php endforeach; ?>
          </div>
        </section>

        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum);">Team-Nachrichten</h2>
          <form method="post" class="stack-form" style="margin-bottom:14px;">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
            <input type="hidden" name="hub_action" value="send_message">
            <input type="text" name="recipient_user" placeholder="Empfänger-Benutzername" required>
            <input type="text" name="subject" placeholder="Betreff" required>
            <textarea name="body" rows="2" placeholder="Nachricht..." required></textarea>
            <button class="btn btn-primary" type="submit">Senden</button>
          </form>

          <div style="display:grid; gap:8px;">
            <?php foreach ($inbox as $m): ?>
              <div style="border:1px solid var(--mosaic-line); border-radius:10px; padding:10px; font-size:0.88rem;">
                <strong><?= $esc((string) $m['subject']) ?></strong>
                <div style="font-size:0.78rem; color:var(--mosaic-muted);">
                  Von <?= $esc((string) $m['sender_user']) ?> an <?= $esc((string) $m['recipient_user']) ?>
                </div>
                <p style="margin:6px 0 0;"><?= nl2br($esc((string) $m['body'])) ?></p>
              </div>
            <?php endforeach; ?>
          </div>
        </section>

        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum);">Raumbuchungen</h2>
          <form method="post" class="stack-form" style="margin-bottom:14px;">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
            <input type="hidden" name="hub_action" value="add_room_booking">
            <select name="room_id" required>
              <option value="">Raum wählen...</option>
              <?php foreach ($rooms as $rm): ?>
                <option value="<?= $esc((string) $rm['id']) ?>"><?= $esc((string) $rm['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <input type="date" name="booking_date" value="<?= $esc(date('Y-m-d')) ?>" required>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
              <input type="time" name="start_time" value="08:00">
              <input type="time" name="end_time" value="09:00">
            </div>
            <input type="text" name="purpose" placeholder="Zweck der Buchung" required>
            <button class="btn btn-primary" type="submit">Buchen</button>
          </form>

          <div style="display:grid; gap:8px;">
            <?php foreach ($bookings as $bk): ?>
              <div style="border:1px solid var(--mosaic-line); border-radius:10px; padding:9px; font-size:0.86rem;">
                <strong><?= $esc((string) $bk['booking_date']) ?></strong> (<?= $esc((string) $bk['start_time']) ?>–<?= $esc((string) $bk['end_time']) ?>):
                <?= $esc((string) $bk['purpose']) ?>
              </div>
            <?php endforeach; ?>
          </div>
        </section>

        <section class="surface">
          <h2 style="margin:0 0 10px; color:var(--mosaic-plum);">Ressourcen &amp; Gesprächsanfragen</h2>
          <?php if (!empty($resources)): ?>
            <div style="display:grid; gap:8px; margin-bottom:14px;">
              <?php foreach ($resources as $res): ?>
                <div style="border:1px solid var(--mosaic-line); border-radius:10px; padding:9px; font-size:0.86rem;">
                  <span class="tag"><?= $esc((string) $res['category']) ?></span>
                  <div style="font-weight:700; margin-top:4px;"><?= $esc((string) $res['title']) ?></div>
                  <div><?= $esc((string) $res['summary']) ?></div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <h3 style="margin:0 0 8px; font-size:0.98rem; color:var(--mosaic-plum);">Aktuelle Anfragen</h3>
          <div style="display:grid; gap:8px;">
            <?php foreach ($supportReqs as $sr): ?>
              <div style="border:1px solid var(--mosaic-line); border-radius:10px; padding:9px; font-size:0.84rem;">
                <strong><?= $esc((string) $sr['topic_category']) ?></strong> · Status: <?= $esc((string) $sr['status']) ?>
                <div style="color:var(--mosaic-muted); margin-top:2px;"><?= $esc((string) $sr['message']) ?></div>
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