<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();
mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function isValidId(string $id): bool
{
    return (bool) preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $id);
}

function csrfToken(): string
{
    if (empty($_SESSION['mosaic_admin_csrf'])) {
        $_SESSION['mosaic_admin_csrf'] = bin2hex(random_bytes(24));
    }
    return (string) $_SESSION['mosaic_admin_csrf'];
}

function verifyCsrf(?string $token): bool
{
    $expected = (string) ($_SESSION['mosaic_admin_csrf'] ?? '');
    return $expected !== '' && is_string($token) && hash_equals($expected, $token);
}

function getMeta(string $key, array $default = []): array
{
    global $db;
    $stmt = $db->prepare("SELECT `meta_value` FROM `mosaic_meta` WHERE `meta_key` = :k LIMIT 1");
    $stmt->execute([':k' => $key]);
    $row = $stmt->fetch();
    if (!$row) {
        return $default;
    }
    $decoded = json_decode((string) $row['meta_value'], true);
    return is_array($decoded) ? array_merge($default, $decoded) : $default;
}

function setMeta(string $key, array $value): void
{
    global $db;
    $stmt = $db->prepare(
        "INSERT INTO `mosaic_meta` (`meta_key`, `meta_value`)
         VALUES (:k, :v)
         ON DUPLICATE KEY UPDATE `meta_value` = VALUES(`meta_value`)"
    );
    $stmt->execute([
        ':k' => $key,
        ':v' => json_encode($value, JSON_UNESCAPED_UNICODE),
    ]);
}

function getAnnouncementsList(): array
{
    $rawMeta = getMeta('announcements', []);
    $items = isset($rawMeta['items']) && is_array($rawMeta['items'])
        ? $rawMeta['items']
        : (array_is_list($rawMeta) ? $rawMeta : []);

    $clean = [];
    foreach ($items as $idx => $row) {
        if (!is_array($row)) {
            continue;
        }
        $title = trim((string) ($row['title'] ?? ''));
        $text = trim((string) ($row['text'] ?? ''));
        if ($title === '' && $text === '') {
            continue;
        }
        $lvl = in_array((string) ($row['level'] ?? 'info'), ['info', 'warning', 'urgent'], true)
            ? (string) $row['level']
            : 'info';
        $clean[] = [
            'id' => isValidId((string) ($row['id'] ?? '')) ? (string) $row['id'] : ('ann_' . ($idx + 1)),
            'enabled' => !empty($row['enabled']),
            'level' => $lvl,
            'title' => $title,
            'text' => $text,
            'cta_label' => trim((string) ($row['cta_label'] ?? '')),
            'cta_url' => trim((string) ($row['cta_url'] ?? '')),
        ];
    }

    if (empty($clean)) {
        $legacy = getMeta('announcement', []);
        $lTitle = trim((string) ($legacy['title'] ?? ''));
        $lText = trim((string) ($legacy['text'] ?? ''));
        if ($lTitle !== '' || $lText !== '') {
            $clean[] = [
                'id' => 'ann_legacy',
                'enabled' => !empty($legacy['enabled']),
                'level' => in_array((string) ($legacy['level'] ?? 'info'), ['info', 'warning', 'urgent'], true)
                    ? (string) $legacy['level']
                    : 'info',
                'title' => $lTitle,
                'text' => $lText,
                'cta_label' => trim((string) ($legacy['cta_label'] ?? '')),
                'cta_url' => trim((string) ($legacy['cta_url'] ?? '')),
            ];
        }
    }

    return $clean;
}

function saveAnnouncementsList(array $items): void
{
    $normalized = array_values($items);
    setMeta('announcements', ['items' => $normalized]);
    $firstActive = null;
    foreach ($normalized as $it) {
        if (!empty($it['enabled'])) {
            $firstActive = $it;
            break;
        }
    }
    if ($firstActive !== null) {
        setMeta('announcement', [
            'enabled' => true,
            'level' => $firstActive['level'],
            'title' => $firstActive['title'],
            'text' => $firstActive['text'],
            'cta_label' => $firstActive['cta_label'],
            'cta_url' => $firstActive['cta_url'],
        ]);
    } else {
        setMeta('announcement', [
            'enabled' => false,
            'level' => 'info',
            'title' => '',
            'text' => '',
            'cta_label' => '',
            'cta_url' => '',
        ]);
    }
}

$errors = [];
$notices = [];

// Login / Logout
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Ungültiges Sicherheitstoken.';
    } else {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $stmt = $db->prepare("SELECT * FROM `mosaic_users` WHERE `username` = :u AND `active` = 1 LIMIT 1");
        $stmt->execute([':u' => $username]);
        $user = $stmt->fetch();
        if ($user && password_verify($password, (string) $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['mosaic_admin_user_id'] = (string) $user['id'];
            mosaicWriteAuditLog($db, $user, 'auth.login', 'user', (string) $user['id'], 'Admin-Login');
            header('Location: admin.php');
            exit;
        }
        $errors[] = 'Benutzername oder Passwort ist ungültig.';
    }
}

if (isset($_GET['logout'])) {
    if (!empty($_SESSION['mosaic_admin_user_id'])) {
        $uStmt = $db->prepare("SELECT * FROM `mosaic_users` WHERE `id` = :id LIMIT 1");
        $uStmt->execute([':id' => (string) $_SESSION['mosaic_admin_user_id']]);
        if ($u = $uStmt->fetch()) {
            mosaicWriteAuditLog($db, $u, 'auth.logout', 'user', (string) $u['id'], 'Admin-Logout');
        }
    }
    unset($_SESSION['mosaic_admin_user_id']);
    header('Location: admin.php');
    exit;
}

$currentUser = null;
if (!empty($_SESSION['mosaic_admin_user_id'])) {
    $uStmt = $db->prepare("SELECT * FROM `mosaic_users` WHERE `id` = :id AND `active` = 1 LIMIT 1");
    $uStmt->execute([':id' => (string) $_SESSION['mosaic_admin_user_id']]);
    $currentUser = $uStmt->fetch() ?: null;
}

$validTabs = ['overview', 'announcement', 'events', 'slides', 'settings', 'users', 'audit'];
$activeTab = in_array($_GET['tab'] ?? 'announcement', $validTabs, true) ? (string) $_GET['tab'] : 'announcement';

if ($currentUser && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'login') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Ungültiges Sicherheitstoken (CSRF). Bitte Seite neu laden.';
    } else {
        $role = (string) ($currentUser['role'] ?? 'editor');
        $canManageSystem = in_array($role, ['superadmin', 'admin'], true);
        $canManageUsers = ($role === 'superadmin');
        $action = (string) ($_POST['action'] ?? '');
        $activeTab = in_array($_POST['tab'] ?? $activeTab, $validTabs, true) ? (string) $_POST['tab'] : $activeTab;

        try {
            if ($action === 'add_announcement') {
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Hinzufügen von Ankündigungen.';
                } else {
                    $title = trim((string) ($_POST['ann_title'] ?? ''));
                    $text = trim((string) ($_POST['ann_text'] ?? ''));
                    if ($title === '' && $text === '') {
                        $errors[] = 'Bitte einen Titel oder Text für die Ankündigung eingeben.';
                    } else {
                        $list = getAnnouncementsList();
                        $newItem = [
                            'id' => 'ann_' . bin2hex(random_bytes(5)),
                            'enabled' => isset($_POST['ann_enabled']) ? !empty($_POST['ann_enabled']) : true,
                            'level' => in_array($_POST['ann_level'] ?? '', ['info', 'warning', 'urgent'], true)
                                ? (string) $_POST['ann_level'] : 'info',
                            'title' => $title !== '' ? $title : 'Hinweis',
                            'text' => $text,
                            'cta_label' => trim((string) ($_POST['ann_cta_label'] ?? '')),
                            'cta_url' => trim((string) ($_POST['ann_cta_url'] ?? '')),
                        ];
                        array_unshift($list, $newItem);
                        saveAnnouncementsList($list);
                        mosaicWriteAuditLog($db, $currentUser, 'announcement.add', 'meta', $newItem['id'], $newItem['title']);
                        $notices[] = 'Ankündigung hinzugefügt und auf Monitor & Startseite aktualisiert.';
                    }
                }
            } elseif ($action === 'toggle_announcement') {
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Umschalten von Ankündigungen.';
                } else {
                    $targetId = trim((string) ($_POST['announcement_id'] ?? ''));
                    $list = getAnnouncementsList();
                    foreach ($list as &$it) {
                        if ((string) $it['id'] === $targetId) {
                            $it['enabled'] = empty($it['enabled']);
                            break;
                        }
                    }
                    unset($it);
                    saveAnnouncementsList($list);
                    mosaicWriteAuditLog($db, $currentUser, 'announcement.toggle', 'meta', $targetId, 'Status geändert');
                    $notices[] = 'Status der Ankündigung aktualisiert.';
                }
            } elseif ($action === 'delete_announcement') {
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Löschen von Ankündigungen.';
                } else {
                    $targetId = trim((string) ($_POST['announcement_id'] ?? ''));
                    $list = getAnnouncementsList();
                    $filtered = array_values(array_filter(
                        $list,
                        static fn(array $it): bool => (string) $it['id'] !== $targetId
                    ));
                    saveAnnouncementsList($filtered);
                    mosaicWriteAuditLog($db, $currentUser, 'announcement.delete', 'meta', $targetId, 'Einzelne Ankündigung gelöscht');
                    $notices[] = 'Ausgewählte Ankündigung gelöscht.';
                }
            } elseif ($action === 'save_event') {
                $id = trim((string) ($_POST['event_id'] ?? ''));
                $title = trim((string) ($_POST['title'] ?? ''));
                $eventDate = trim((string) ($_POST['event_date'] ?? ''));
                if ($title === '' || $eventDate === '') {
                    $errors[] = 'Titel und Datum sind für einen Termin Pflicht.';
                } else {
                    $recordId = ($id !== '' && isValidId($id)) ? $id : ('ev_' . bin2hex(random_bytes(5)));
                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_events`
                         (`id`, `title`, `event_date`, `start_time`, `end_time`, `location`, `category`, `description`, `created_at`)
                         VALUES (:id, :title, :event_date, :start_time, :end_time, :location, :category, :description, :created_at)
                         ON DUPLICATE KEY UPDATE
                           `title` = VALUES(`title`),
                           `event_date` = VALUES(`event_date`),
                           `start_time` = VALUES(`start_time`),
                           `end_time` = VALUES(`end_time`),
                           `location` = VALUES(`location`),
                           `category` = VALUES(`category`),
                           `description` = VALUES(`description`)"
                    );
                    $stmt->execute([
                        ':id' => $recordId,
                        ':title' => $title,
                        ':event_date' => $eventDate,
                        ':start_time' => trim((string) ($_POST['start_time'] ?? '')),
                        ':end_time' => trim((string) ($_POST['end_time'] ?? '')),
                        ':location' => trim((string) ($_POST['location'] ?? '')),
                        ':category' => trim((string) ($_POST['category'] ?? 'Allgemein')),
                        ':description' => trim((string) ($_POST['description'] ?? '')),
                        ':created_at' => date('Y-m-d H:i:s'),
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'event.save', 'event', $recordId, $title);
                    $notices[] = 'Termin gespeichert.';
                }
            } elseif ($action === 'delete_event') {
                $id = trim((string) ($_POST['event_id'] ?? ''));
                if (isValidId($id)) {
                    $stmt = $db->prepare("DELETE FROM `mosaic_events` WHERE `id` = :id");
                    $stmt->execute([':id' => $id]);
                    mosaicWriteAuditLog($db, $currentUser, 'event.delete', 'event', $id, 'Termin gelöscht');
                    $notices[] = 'Termin gelöscht.';
                }
            } elseif ($action === 'save_slide') {
                $id = trim((string) ($_POST['slide_id'] ?? ''));
                $title = trim((string) ($_POST['title'] ?? ''));
                if ($title === '') {
                    $errors[] = 'Bitte einen Folientitel eingeben.';
                } else {
                    $recordId = ($id !== '' && isValidId($id)) ? $id : ('sl_' . bin2hex(random_bytes(5)));
                    $stmt = $db->prepare(
                        "INSERT INTO `mosaic_slides`
                         (`id`, `title`, `badge`, `body`, `image_url`, `duration_sec`, `audience`, `sort_order`, `visible`)
                         VALUES (:id, :title, :badge, :body, :image_url, :duration_sec, :audience, :sort_order, :visible)
                         ON DUPLICATE KEY UPDATE
                           `title` = VALUES(`title`),
                           `badge` = VALUES(`badge`),
                           `body` = VALUES(`body`),
                           `image_url` = VALUES(`image_url`),
                           `duration_sec` = VALUES(`duration_sec`),
                           `audience` = VALUES(`audience`),
                           `sort_order` = VALUES(`sort_order`),
                           `visible` = VALUES(`visible`)"
                    );
                    $stmt->execute([
                        ':id' => $recordId,
                        ':title' => $title,
                        ':badge' => trim((string) ($_POST['badge'] ?? 'Info')),
                        ':body' => trim((string) ($_POST['body'] ?? '')),
                        ':image_url' => trim((string) ($_POST['image_url'] ?? '')),
                        ':duration_sec' => max(4, min(120, (int) ($_POST['duration_sec'] ?? 12))),
                        ':audience' => in_array($_POST['audience'] ?? 'both', ['both', 'public', 'teachers'], true)
                            ? (string) $_POST['audience'] : 'both',
                        ':sort_order' => (int) ($_POST['sort_order'] ?? 10),
                        ':visible' => !empty($_POST['visible']) ? 1 : 0,
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'slide.save', 'slide', $recordId, $title);
                    $notices[] = 'Monitor-Folie gespeichert.';
                }
            } elseif ($action === 'delete_slide') {
                $id = trim((string) ($_POST['slide_id'] ?? ''));
                if (isValidId($id)) {
                    $stmt = $db->prepare("DELETE FROM `mosaic_slides` WHERE `id` = :id");
                    $stmt->execute([':id' => $id]);
                    mosaicWriteAuditLog($db, $currentUser, 'slide.delete', 'slide', $id, 'Folie gelöscht');
                    $notices[] = 'Monitor-Folie gelöscht.';
                }
            } elseif ($action === 'save_settings') {
                if (!$canManageSystem) {
                    $errors[] = 'Keine Berechtigung zum Ändern der Einstellungen.';
                } else {
                    setMeta('display_config', [
                        'layout' => in_array($_POST['layout'] ?? 'split', ['split', 'full', 'cards'], true)
                            ? (string) $_POST['layout'] : 'split',
                        'audience' => in_array($_POST['audience'] ?? 'all', ['all', 'public', 'teachers'], true)
                            ? (string) $_POST['audience'] : 'all',
                        'auto_rotate' => !empty($_POST['auto_rotate']),
                        'ticker_enabled' => !empty($_POST['ticker_enabled']),
                        'ticker_speed' => max(8, min(90, (int) ($_POST['ticker_speed'] ?? 24))),
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'settings.save', 'meta', 'display_config', 'Display-Einstellungen aktualisiert');
                    $notices[] = 'Einstellungen gespeichert.';
                }
            } elseif ($action === 'create_user') {
                if (!$canManageUsers) {
                    $errors[] = 'Nur Superadmins dürfen Benutzer anlegen.';
                } else {
                    $uName = trim((string) ($_POST['new_username'] ?? ''));
                    $dName = trim((string) ($_POST['new_name'] ?? ''));
                    $pass = (string) ($_POST['new_password'] ?? '');
                    $uRole = in_array($_POST['new_role'] ?? 'editor', ['editor', 'admin', 'superadmin'], true)
                        ? (string) $_POST['new_role'] : 'editor';
                    if ($uName === '' || strlen($pass) < 8) {
                        $errors[] = 'Benutzername und ein Passwort mit mindestens 8 Zeichen sind erforderlich.';
                    } else {
                        $newId = 'usr_' . bin2hex(random_bytes(5));
                        $stmt = $db->prepare(
                            "INSERT INTO `mosaic_users` (`id`, `username`, `name`, `password_hash`, `role`, `active`, `created_at`)
                             VALUES (:id, :username, :name, :hash, :role, 1, :created_at)"
                        );
                        $stmt->execute([
                            ':id' => $newId,
                            ':username' => $uName,
                            ':name' => $dName !== '' ? $dName : $uName,
                            ':hash' => password_hash($pass, PASSWORD_DEFAULT),
                            ':role' => $uRole,
                            ':created_at' => date('Y-m-d H:i:s'),
                        ]);
                        mosaicWriteAuditLog($db, $currentUser, 'user.create', 'user', $newId, $uName);
                        $notices[] = 'Benutzer angelegt.';
                    }
                }
            }
        } catch (Throwable $e) {
            $errors[] = 'Fehler beim Speichern: ' . $e->getMessage();
        }
    }
}

$displayConfig = getMeta('display_config', [
    'layout' => 'split',
    'audience' => 'all',
    'auto_rotate' => true,
    'ticker_enabled' => true,
    'ticker_speed' => 24,
]);
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mosaic Admin</title>
<style>
  :root {
    --mosaic-bg: #f7f4f1;
    --mosaic-surface: #ffffff;
    --mosaic-ink: #1e1824;
    --mosaic-muted: #5b5266;
    --mosaic-plum: #3b1d4a;
    --mosaic-wine: #8e1e48;
    --mosaic-line: rgba(30, 24, 36, 0.12);
    --mosaic-radius: 14px;
  }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    font-family: system-ui, -apple-system, sans-serif;
    background: var(--mosaic-bg);
    color: var(--mosaic-ink);
  }
  .wrap { max-width: 1180px; margin: 0 auto; padding: 20px; }
  .topbar {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px;
    background: var(--mosaic-surface); border: 1px solid var(--mosaic-line); border-radius: var(--mosaic-radius); padding: 14px 18px;
    margin-bottom: 18px;
  }
  .tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 18px; }
  .tab {
    text-decoration: none; color: var(--mosaic-ink); background: var(--mosaic-surface);
    border: 1px solid var(--mosaic-line); border-radius: 999px; padding: 8px 14px; font-weight: 600; font-size: 0.9rem;
  }
  .tab.active { background: var(--mosaic-plum); color: #fff; border-color: var(--mosaic-plum); }
  .surface {
    background: var(--mosaic-surface); border: 1px solid var(--mosaic-line); border-radius: var(--mosaic-radius); padding: 18px;
    margin-bottom: 16px;
  }
  .grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px; }
  .field { margin-bottom: 12px; }
  label { display: block; font-size: 0.86rem; font-weight: 600; margin-bottom: 4px; }
  input[type="text"], input[type="password"], input[type="date"], input[type="time"], input[type="number"], select, textarea {
    width: 100%; padding: 9px 11px; border: 1px solid var(--mosaic-line); border-radius: 10px; font: inherit; background: #fff;
  }
  .btn {
    display: inline-flex; align-items: center; gap: 6px; padding: 9px 14px; border-radius: 10px;
    border: 1px solid transparent; font-weight: 600; font-size: 0.9rem; cursor: pointer; text-decoration: none;
  }
  .btn-sm { padding: 6px 10px; font-size: 0.82rem; border-radius: 8px; }
  .btn-danger { background: #b42318; color: #fff; }
  .notice { background: #ecfdf3; border: 1px solid #abefc6; color: #067647; padding: 10px 14px; border-radius: 10px; margin-bottom: 14px; }
  .error { background: #fef3f2; border: 1px solid #fecdca; color: #b42318; padding: 10px 14px; border-radius: 10px; margin-bottom: 14px; }
  .user-row {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px;
    padding: 12px 0; border-bottom: 1px solid var(--mosaic-line);
  }
  .user-row:last-child { border-bottom: 0; }
  .tag { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 0.76rem; font-weight: 700; background: #f2eef6; color: var(--mosaic-plum); }
  table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
  th, td { text-align: left; padding: 9px 8px; border-bottom: 1px solid var(--mosaic-line); vertical-align: top; }
</style>
</head>
<body>
<div class="wrap">
<?php if (!$currentUser): ?>
  <div class="surface" style="max-width:440px; margin:48px auto;">
    <h1 style="margin:0 0 8px; color:var(--mosaic-plum);">Mosaic Admin-Login</h1>
    <p style="margin:0 0 16px; color:var(--mosaic-muted);">Bitte mit deinem Admin-Zugang anmelden.</p>
    <?php foreach ($errors as $err): ?><div class="error"><?= h($err) ?></div><?php endforeach; ?>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
      <input type="hidden" name="action" value="login">
      <div class="field">
        <label for="username">Benutzername</label>
        <input id="username" name="username" type="text" required autocomplete="username">
      </div>
      <div class="field">
        <label for="password">Passwort</label>
        <input id="password" name="password" type="password" required autocomplete="current-password">
      </div>
      <button class="btn" style="background:var(--mosaic-plum); color:#fff; width:100%; justify-content:center;" type="submit">Anmelden</button>
    </form>
  </div>
<?php else:
  $role = (string) ($currentUser['role'] ?? 'editor');
  $canManageSystem = in_array($role, ['superadmin', 'admin'], true);
  $canManageUsers = ($role === 'superadmin');
?>
  <div class="topbar">
    <div>
      <strong>Mosaic Verwaltung</strong>
      <span class="tag" style="margin-left:8px;"><?= h((string) ($currentUser['name'] ?? $currentUser['username'])) ?> (<?= h($role) ?>)</span>
    </div>
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
      <a class="btn btn-sm" style="border:1px solid var(--mosaic-line); color:var(--mosaic-ink);" href="index.php" target="_blank">Startseite</a>
      <a class="btn btn-sm" style="border:1px solid var(--mosaic-line); color:var(--mosaic-ink);" href="display.php" target="_blank">Monitor öffnen</a>
      <a class="btn btn-sm btn-danger" href="admin.php?logout=1">Abmelden</a>
    </div>
  </div>

  <nav class="tabs">
    <a class="tab <?= $activeTab === 'announcement' ? 'active' : '' ?>" href="admin.php?tab=announcement">Ankündigungen</a>
    <a class="tab <?= $activeTab === 'slides' ? 'active' : '' ?>" href="admin.php?tab=slides">Monitor-Folien</a>
    <a class="tab <?= $activeTab === 'events' ? 'active' : '' ?>" href="admin.php?tab=events">Termine</a>
    <a class="tab <?= $activeTab === 'settings' ? 'active' : '' ?>" href="admin.php?tab=settings">Display-Settings</a>
    <a class="tab <?= $activeTab === 'overview' ? 'active' : '' ?>" href="admin.php?tab=overview">Übersicht</a>
    <?php if ($canManageUsers): ?>
      <a class="tab <?= $activeTab === 'users' ? 'active' : '' ?>" href="admin.php?tab=users">Benutzer</a>
    <?php endif; ?>
    <a class="tab <?= $activeTab === 'audit' ? 'active' : '' ?>" href="admin.php?tab=audit">Protokoll</a>
  </nav>

  <?php foreach ($notices as $n): ?><div class="notice"><?= h($n) ?></div><?php endforeach; ?>
  <?php foreach ($errors as $e): ?><div class="error"><?= h($e) ?></div><?php endforeach; ?>

  <?php if ($activeTab === 'announcement'):
    $announcementsList = getAnnouncementsList();
  ?>
    <div class="grid-2">
      <div class="surface">
        <h2 style="margin:0 0 8px; font-size:1.2rem; color:var(--mosaic-plum);">Schnell-Ankündigung anlegen</h2>
        <p style="margin:0 0 12px; color:var(--mosaic-muted); font-size:0.88rem;">
          Vorlage klicken oder direkt Titel &amp; Text absenden – geht sofort live auf Monitor &amp; Startseite.
        </p>

        <div style="display:flex; gap:6px; flex-wrap:wrap; margin-bottom:14px;">
          <button type="button" class="btn btn-sm" style="border:1px solid var(--mosaic-line);" onclick="fillAnnPreset('info', 'Safe Space geöffnet', 'Der Mosaic Safe Space ist in den Pausen für euch geöffnet.')">+ Safe Space offen</button>
          <button type="button" class="btn btn-sm" style="border:1px solid var(--mosaic-line);" onclick="fillAnnPreset('warning', 'Raumänderung', 'Heute findet das Treffen im Ausweichraum statt.')">+ Raumänderung</button>
          <button type="button" class="btn btn-sm" style="border:1px solid var(--mosaic-line);" onclick="fillAnnPreset('urgent', 'Wichtige Info', 'Bitte aktuelle Durchsage bzw. Aushang beachten.')">+ Wichtig</button>
        </div>

        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
          <input type="hidden" name="tab" value="announcement">
          <input type="hidden" name="action" value="add_announcement">

          <div class="grid-2">
            <div class="field">
              <label for="ann_title">Kurz-Titel *</label>
              <input id="ann_title" name="ann_title" type="text" required placeholder="z. B. Pause heute">
            </div>
            <div class="field">
              <label for="ann_level">Stil</label>
              <select id="ann_level" name="ann_level">
                <option value="info">Info</option>
                <option value="warning">Hinweis</option>
                <option value="urgent">Wichtig</option>
              </select>
            </div>
          </div>
          <div class="field">
            <label for="ann_text">Text *</label>
            <textarea id="ann_text" name="ann_text" rows="2" required placeholder="Kurzer Hinweis für Startseite &amp; Monitor…"></textarea>
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="ann_cta_label">Button-Text (optional)</label>
              <input id="ann_cta_label" name="ann_cta_label" type="text" placeholder="z. B. Mehr Infos">
            </div>
            <div class="field">
              <label for="ann_cta_url">Button-Link (optional)</label>
              <input id="ann_cta_url" name="ann_cta_url" type="text" placeholder="z. B. mosaic_hub.php">
            </div>
          </div>
          <div class="field">
            <label style="display:inline-flex; align-items:center; gap:8px;">
              <input type="checkbox" name="ann_enabled" checked>
              Sofort aktiv anzeigen
            </label>
          </div>
          <button class="btn" style="background:var(--mosaic-wine); color:#fff;" type="submit">Schnell hinzufügen</button>
        </form>
      </div>

      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Vorhandene Ankündigungen (<?= count($announcementsList) ?>)</h2>
        <?php if (empty($announcementsList)): ?>
          <p style="margin:0; color:var(--mosaic-muted);">Keine Ankündigungen vorhanden.</p>
        <?php else: ?>
          <?php foreach ($announcementsList as $ann): ?>
            <div class="user-row">
              <div style="min-width:0; flex:1;">
                <span class="tag"><?= h((string) $ann['level']) ?></span>
                <span class="tag" style="margin-left:4px;"><?= !empty($ann['enabled']) ? 'Aktiv' : 'Aus' ?></span>
                <strong style="margin-left:6px;"><?= h((string) $ann['title']) ?></strong>
                <?php if ((string) $ann['text'] !== ''): ?>
                  <div style="font-size:0.88rem; color:var(--mosaic-muted); margin-top:4px;"><?= h((string) $ann['text']) ?></div>
                <?php endif; ?>
              </div>
              <div style="display:flex; gap:6px; flex-wrap:wrap;">
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                  <input type="hidden" name="tab" value="announcement">
                  <input type="hidden" name="action" value="toggle_announcement">
                  <input type="hidden" name="announcement_id" value="<?= h((string) $ann['id']) ?>">
                  <button class="btn btn-sm" style="border:1px solid var(--mosaic-line);" type="submit">
                    <?= !empty($ann['enabled']) ? 'Deaktivieren' : 'Aktivieren' ?>
                  </button>
                </form>
                <form method="post" onsubmit="return confirm('Diese Ankündigung löschen?');">
                  <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                  <input type="hidden" name="tab" value="announcement">
                  <input type="hidden" name="action" value="delete_announcement">
                  <input type="hidden" name="announcement_id" value="<?= h((string) $ann['id']) ?>">
                  <button class="btn btn-sm btn-danger" type="submit">Löschen</button>
                </form>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
    <script>
    function fillAnnPreset(level, title, text) {
      const l = document.getElementById('ann_level');
      const t = document.getElementById('ann_title');
      const b = document.getElementById('ann_text');
      if (l) l.value = level;
      if (t) t.value = title;
      if (b) b.value = text;
      if (b) b.focus();
    }
    </script>

  <?php elseif ($activeTab === 'slides'):
    $slidesList = $db->query("SELECT * FROM `mosaic_slides` ORDER BY `sort_order` ASC, `id` ASC")->fetchAll();
  ?>
    <div class="grid-2">
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Monitor-Folie anlegen / bearbeiten</h2>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
          <input type="hidden" name="tab" value="slides">
          <input type="hidden" name="action" value="save_slide">
          <div class="field">
            <label for="slide_id">ID (leer = neu)</label>
            <input id="slide_id" name="slide_id" type="text" placeholder="z. B. sl_welcome">
          </div>
          <div class="field">
            <label for="sl_title">Titel *</label>
            <input id="sl_title" name="title" type="text" required>
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="sl_badge">Badge</label>
              <input id="sl_badge" name="badge" type="text" value="Info">
            </div>
            <div class="field">
              <label for="sl_duration">Dauer (Sek.)</label>
              <input id="sl_duration" name="duration_sec" type="number" min="4" max="120" value="12">
            </div>
          </div>
          <div class="field">
            <label for="sl_body">Text</label>
            <textarea id="sl_body" name="body" rows="3"></textarea>
          </div>
          <div class="field">
            <label for="sl_image">Bild-URL (optional)</label>
            <input id="sl_image" name="image_url" type="text">
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="sl_audience">Zielgruppe</label>
              <select id="sl_audience" name="audience">
                <option value="both">Alle</option>
                <option value="public">Öffentlich</option>
                <option value="teachers">Lehrkräfte</option>
              </select>
            </div>
            <div class="field">
              <label for="sl_sort">Reihenfolge</label>
              <input id="sl_sort" name="sort_order" type="number" value="10">
            </div>
          </div>
          <div class="field">
            <label style="display:inline-flex; align-items:center; gap:8px;">
              <input type="checkbox" name="visible" checked> Sichtbar auf Monitor
            </label>
          </div>
          <button class="btn" style="background:var(--mosaic-plum); color:#fff;" type="submit">Folie speichern</button>
        </form>
      </div>
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Aktuelle Folien (<?= count($slidesList) ?>)</h2>
        <?php foreach ($slidesList as $sl): ?>
          <div class="user-row">
            <div>
              <span class="tag">#<?= (int) $sl['sort_order'] ?></span>
              <strong style="margin-left:6px;"><?= h((string) $sl['title']) ?></strong>
              <span class="tag" style="margin-left:6px;"><?= !empty($sl['visible']) ? 'Sichtbar' : 'Ausgeblendet' ?></span>
            </div>
            <form method="post" onsubmit="return confirm('Folie löschen?');">
              <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
              <input type="hidden" name="tab" value="slides">
              <input type="hidden" name="action" value="delete_slide">
              <input type="hidden" name="slide_id" value="<?= h((string) $sl['id']) ?>">
              <button class="btn btn-sm btn-danger" type="submit">Löschen</button>
            </form>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

  <?php elseif ($activeTab === 'events'):
    $eventsList = $db->query("SELECT * FROM `mosaic_events` ORDER BY `event_date` ASC, `start_time` ASC")->fetchAll();
  ?>
    <div class="grid-2">
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Termin anlegen / bearbeiten</h2>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
          <input type="hidden" name="tab" value="events">
          <input type="hidden" name="action" value="save_event">
          <div class="field">
            <label for="ev_title">Titel *</label>
            <input id="ev_title" name="title" type="text" required>
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="ev_date">Datum *</label>
              <input id="ev_date" name="event_date" type="date" required value="<?= h(date('Y-m-d')) ?>">
            </div>
            <div class="field">
              <label for="ev_start">Startzeit</label>
              <input id="ev_start" name="start_time" type="time">
            </div>
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="ev_loc">Ort</label>
              <input id="ev_loc" name="location" type="text">
            </div>
            <div class="field">
              <label for="ev_cat">Kategorie</label>
              <input id="ev_cat" name="category" type="text" value="Allgemein">
            </div>
          </div>
          <div class="field">
            <label for="ev_desc">Beschreibung</label>
            <textarea id="ev_desc" name="description" rows="2"></textarea>
          </div>
          <button class="btn" style="background:var(--mosaic-plum); color:#fff;" type="submit">Termin speichern</button>
        </form>
      </div>
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Termine (<?= count($eventsList) ?>)</h2>
        <?php foreach ($eventsList as $ev): ?>
          <div class="user-row">
            <div>
              <strong><?= h((string) $ev['title']) ?></strong>
              <div style="font-size:0.86rem; color:var(--mosaic-muted);"><?= h((string) $ev['event_date']) ?> <?= h((string) $ev['start_time']) ?> <?= h((string) $ev['location']) ?></div>
            </div>
            <form method="post" onsubmit="return confirm('Termin löschen?');">
              <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
              <input type="hidden" name="tab" value="events">
              <input type="hidden" name="action" value="delete_event">
              <input type="hidden" name="event_id" value="<?= h((string) $ev['id']) ?>">
              <button class="btn btn-sm btn-danger" type="submit">Löschen</button>
            </form>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

  <?php elseif ($activeTab === 'settings'): ?>
    <div class="surface" style="max-width:640px;">
      <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Display-Einstellungen</h2>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
        <input type="hidden" name="tab" value="settings">
        <input type="hidden" name="action" value="save_settings">
        <div class="grid-2">
          <div class="field">
            <label for="layout">Monitor-Layout</label>
            <select id="layout" name="layout">
              <option value="split" <?= ($displayConfig['layout'] ?? 'split') === 'split' ? 'selected' : '' ?>>Geteilt (Folie + Termine)</option>
              <option value="full" <?= ($displayConfig['layout'] ?? '') === 'full' ? 'selected' : '' ?>>Vollbild-Folie</option>
              <option value="cards" <?= ($displayConfig['layout'] ?? '') === 'cards' ? 'selected' : '' ?>>Kartenansicht</option>
            </select>
          </div>
          <div class="field">
            <label for="audience">Zielgruppe</label>
            <select id="audience" name="audience">
              <option value="all" <?= ($displayConfig['audience'] ?? 'all') === 'all' ? 'selected' : '' ?>>Alle</option>
              <option value="public" <?= ($displayConfig['audience'] ?? '') === 'public' ? 'selected' : '' ?>>Öffentlich</option>
              <option value="teachers" <?= ($displayConfig['audience'] ?? '') === 'teachers' ? 'selected' : '' ?>>Lehrkräfte</option>
            </select>
          </div>
        </div>
        <div class="field">
          <label for="ticker_speed">Laufband-Geschwindigkeit (Sek.)</label>
          <input id="ticker_speed" name="ticker_speed" type="number" min="8" max="90" value="<?= (int) ($displayConfig['ticker_speed'] ?? 24) ?>">
        </div>
        <div class="field">
          <label style="display:inline-flex; align-items:center; gap:8px;">
            <input type="checkbox" name="auto_rotate" <?= !empty($displayConfig['auto_rotate']) ? 'checked' : '' ?>> Folien automatisch wechseln
          </label>
        </div>
        <div class="field">
          <label style="display:inline-flex; align-items:center; gap:8px;">
            <input type="checkbox" name="ticker_enabled" <?= !empty($displayConfig['ticker_enabled']) ? 'checked' : '' ?>> Ankündigungs-Laufband anzeigen
          </label>
        </div>
        <button class="btn" style="background:var(--mosaic-plum); color:#fff;" type="submit">Einstellungen speichern</button>
      </form>
    </div>

  <?php elseif ($activeTab === 'users' && $canManageUsers):
    $usersList = $db->query("SELECT `id`, `username`, `name`, `role`, `active`, `created_at` FROM `mosaic_users` ORDER BY `created_at` DESC")->fetchAll();
  ?>
    <div class="grid-2">
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Neuen Benutzer anlegen</h2>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
          <input type="hidden" name="tab" value="users">
          <input type="hidden" name="action" value="create_user">
          <div class="field">
            <label for="new_username">Benutzername *</label>
            <input id="new_username" name="new_username" type="text" required>
          </div>
          <div class="field">
            <label for="new_name">Anzeigename</label>
            <input id="new_name" name="new_name" type="text">
          </div>
          <div class="field">
            <label for="new_role">Rolle</label>
            <select id="new_role" name="new_role">
              <option value="editor">Editor</option>
              <option value="admin">Admin</option>
              <option value="superadmin">Superadmin</option>
            </select>
          </div>
          <div class="field">
            <label for="new_password">Passwort (min. 8 Zeichen) *</label>
            <input id="new_password" name="new_password" type="password" minlength="8" required>
          </div>
          <button class="btn" style="background:var(--mosaic-plum); color:#fff;" type="submit">Benutzer erstellen</button>
        </form>
      </div>
      <div class="surface">
        <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Benutzer (<?= count($usersList) ?>)</h2>
        <?php foreach ($usersList as $u): ?>
          <div class="user-row">
            <div>
              <strong><?= h((string) $u['name']) ?></strong>
              <span style="color:var(--mosaic-muted);">(@<?= h((string) $u['username']) ?>)</span>
            </div>
            <span class="tag"><?= h((string) $u['role']) ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

  <?php elseif ($activeTab === 'audit'):
    $logs = $db->query("SELECT * FROM `mosaic_audit_log` ORDER BY `id` DESC LIMIT 40")->fetchAll();
  ?>
    <div class="surface">
      <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Aktionsprotokoll</h2>
      <table>
        <thead>
          <tr><th>Zeit</th><th>Benutzer</th><th>Aktion</th><th>Details</th></tr>
        </thead>
        <tbody>
        <?php foreach ($logs as $lg): ?>
          <tr>
            <td><?= h((string) $lg['created_at']) ?></td>
            <td><?= h((string) $lg['actor_name']) ?></td>
            <td><span class="tag"><?= h((string) $lg['action']) ?></span></td>
            <td><?= h((string) $lg['summary']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

  <?php else:
    $slideCnt = (int) $db->query("SELECT COUNT(*) FROM `mosaic_slides`")->fetchColumn();
    $eventCnt = (int) $db->query("SELECT COUNT(*) FROM `mosaic_events`")->fetchColumn();
    $annCnt = count(getAnnouncementsList());
  ?>
    <div class="surface">
      <h2 style="margin:0 0 12px; font-size:1.2rem; color:var(--mosaic-plum);">Systemübersicht</h2>
      <p>App-Version: <strong><?= h(MOSAIC_APP_VERSION) ?></strong> · Schema: <strong><?= h(mosaicGetSchemaVersion($db)) ?></strong></p>
      <p>Ankündigungen: <strong><?= $annCnt ?></strong> · Monitor-Folien: <strong><?= $slideCnt ?></strong> · Termine: <strong><?= $eventCnt ?></strong></p>
    </div>
  <?php endif; ?>
<?php endif; ?>
</div>
</body>
</html>