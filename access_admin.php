<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();

if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

$db = stavoDb();
$currentUser = isset($_SESSION['stavo_db_user']) && is_string($_SESSION['stavo_db_user'])
    ? strtolower(trim($_SESSION['stavo_db_user']))
    : '';
if ($currentUser === '' || !stavoHasPermission($db, $currentUser, 'system.manage')) {
    http_response_code(403);
    exit('Keine Berechtigung zur Verwaltung von Gruppen und Zugriffsrechten.');
}

function accessAdminEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function accessAdminCsrfToken(): string
{
    if (empty($_SESSION['access_admin_csrf'])) {
        $_SESSION['access_admin_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['access_admin_csrf'];
}

function accessAdminGroupId(): string
{
    $value = $_POST['group_id'] ?? '';
    if (!is_string($value) || !preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $value)) {
        throw new InvalidArgumentException('Ungültige Gruppen-ID.');
    }
    return $value;
}

function accessAdminRequireGroup(PDO $db, string $groupId): array
{
    $stmt = $db->prepare("SELECT `id`, `name`, `is_system` FROM `stavo_access_groups` WHERE `id` = :id LIMIT 1");
    $stmt->execute([':id' => $groupId]);
    $group = $stmt->fetch();
    if (!$group) {
        throw new InvalidArgumentException('Gruppe nicht gefunden.');
    }
    return $group;
}

$errors = [];
$notices = [];
$status = $_GET['status'] ?? '';
if ($status === 'saved') {
    $notices[] = 'Zugriffsänderungen gespeichert.';
} elseif ($status === 'deleted') {
    $notices[] = 'Gruppe gelöscht.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf) || !hash_equals(accessAdminCsrfToken(), $csrf)) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        try {
            $action = $_POST['action'] ?? '';
            if (!is_string($action)) {
                throw new InvalidArgumentException('Ungültige Aktion.');
            }

            if ($action === 'create_group') {
                $name = $_POST['group_name'] ?? '';
                $description = $_POST['group_description'] ?? '';
                if (!is_string($name) || !is_string($description)) {
                    throw new InvalidArgumentException('Ungültige Gruppendaten.');
                }
                $name = trim($name);
                $description = trim($description);
                if ($name === '' || mb_strlen($name, 'UTF-8') > 120 || mb_strlen($description, 'UTF-8') > 255) {
                    throw new InvalidArgumentException('Bitte einen Gruppennamen angeben und die Textlängen beachten.');
                }

                $groupId = 'grp_' . bin2hex(random_bytes(12));
                $groupKey = 'custom_' . bin2hex(random_bytes(12));
                $db->beginTransaction();
                try {
                    $db->prepare(
                        "INSERT INTO `stavo_access_groups` (`id`, `group_key`, `name`, `description`, `created_by`)
                         VALUES (:id, :group_key, :name, :description, :created_by)"
                    )->execute([
                        ':id' => $groupId,
                        ':group_key' => $groupKey,
                        ':name' => $name,
                        ':description' => $description,
                        ':created_by' => $currentUser,
                    ]);
                    $permissionStmt = $db->prepare(
                        "INSERT INTO `stavo_group_permissions` (`group_id`, `perm_key`, `allowed`)
                         VALUES (:group_id, :perm_key, 1)"
                    );
                    foreach (['groups.workspace.view', 'groups.workspace.manage'] as $permission) {
                        $permissionStmt->execute([':group_id' => $groupId, ':perm_key' => $permission]);
                    }
                    stavoWriteAuditLog($db, $currentUser, 'access.group.create', 'access_group', $groupId, $name);
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $e;
                }
            } elseif ($action === 'update_group') {
                $groupId = accessAdminGroupId();
                accessAdminRequireGroup($db, $groupId);
                $name = $_POST['group_name'] ?? '';
                $description = $_POST['group_description'] ?? '';
                if (!is_string($name) || !is_string($description)) {
                    throw new InvalidArgumentException('Ungültige Gruppendaten.');
                }
                $name = trim($name);
                $description = trim($description);
                if ($name === '' || mb_strlen($name, 'UTF-8') > 120 || mb_strlen($description, 'UTF-8') > 255) {
                    throw new InvalidArgumentException('Bitte einen Gruppennamen angeben und die Textlängen beachten.');
                }
                $stmt = $db->prepare(
                    "UPDATE `stavo_access_groups` SET `name` = :name, `description` = :description WHERE `id` = :id"
                );
                $stmt->execute([':name' => $name, ':description' => $description, ':id' => $groupId]);
                stavoWriteAuditLog($db, $currentUser, 'access.group.update', 'access_group', $groupId, $name);
            } elseif ($action === 'save_group_members') {
                $groupId = accessAdminGroupId();
                accessAdminRequireGroup($db, $groupId);
                $members = $_POST['members'] ?? [];
                if (!is_array($members)) {
                    throw new InvalidArgumentException('Ungültige Gruppenzuordnung.');
                }
                $validUserIds = array_map(
                    'intval',
                    $db->query("SELECT `id` FROM `stavo_users`")->fetchAll(PDO::FETCH_COLUMN)
                );
                $memberIds = [];
                foreach ($members as $memberId) {
                    $validatedId = filter_var($memberId, FILTER_VALIDATE_INT);
                    if ($validatedId === false || !in_array((int) $validatedId, $validUserIds, true)) {
                        throw new InvalidArgumentException('Eine ausgewählte Person existiert nicht mehr.');
                    }
                    $memberIds[] = (int) $validatedId;
                }
                $memberIds = array_values(array_unique($memberIds));
                $db->beginTransaction();
                try {
                    $db->prepare("DELETE FROM `stavo_group_members` WHERE `group_id` = :group_id")
                        ->execute([':group_id' => $groupId]);
                    $memberStmt = $db->prepare(
                        "INSERT INTO `stavo_group_members` (`group_id`, `user_id`) VALUES (:group_id, :user_id)"
                    );
                    foreach ($memberIds as $memberId) {
                        $memberStmt->execute([':group_id' => $groupId, ':user_id' => $memberId]);
                    }
                    stavoWriteAuditLog($db, $currentUser, 'access.group.members', 'access_group', $groupId, count($memberIds) . ' Mitglieder');
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $e;
                }
            } elseif ($action === 'save_group_permissions') {
                $groupId = accessAdminGroupId();
                accessAdminRequireGroup($db, $groupId);
                $submittedPermissions = $_POST['permissions'] ?? [];
                if (!is_array($submittedPermissions)) {
                    throw new InvalidArgumentException('Ungültige Gruppenrechte.');
                }
                $knownPermissions = $db->query("SELECT `perm_key` FROM `stavo_permissions`")->fetchAll(PDO::FETCH_COLUMN);
                $knownPermissionSet = array_fill_keys($knownPermissions, true);
                $db->beginTransaction();
                try {
                    $writeStmt = $db->prepare(
                        "INSERT INTO `stavo_group_permissions` (`group_id`, `perm_key`, `allowed`)
                         VALUES (:group_id, :perm_key, :allowed)
                         ON DUPLICATE KEY UPDATE `allowed` = VALUES(`allowed`)"
                    );
                    $deleteStmt = $db->prepare(
                        "DELETE FROM `stavo_group_permissions` WHERE `group_id` = :group_id AND `perm_key` = :perm_key"
                    );
                    foreach ($submittedPermissions as $permissionKey => $value) {
                        if (!is_string($permissionKey) || !isset($knownPermissionSet[$permissionKey]) || !is_string($value)) {
                            throw new InvalidArgumentException('Unbekannte Berechtigung.');
                        }
                        if ($value === 'inherit') {
                            $deleteStmt->execute([':group_id' => $groupId, ':perm_key' => $permissionKey]);
                        } elseif ($value === 'allow' || $value === 'deny') {
                            $writeStmt->execute([
                                ':group_id' => $groupId,
                                ':perm_key' => $permissionKey,
                                ':allowed' => $value === 'allow' ? 1 : 0,
                            ]);
                        } else {
                            throw new InvalidArgumentException('Ungültige Gruppenberechtigung.');
                        }
                    }
                    stavoWriteAuditLog($db, $currentUser, 'access.group.permissions', 'access_group', $groupId, 'Gruppenrechte geändert');
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $e;
                }
            } elseif ($action === 'save_user_permission') {
                $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
                $permissionKey = $_POST['permission_key'] ?? '';
                $decision = $_POST['decision'] ?? '';
                if ($userId === false || !is_string($permissionKey) || !is_string($decision)) {
                    throw new InvalidArgumentException('Ungültige Person oder Berechtigung.');
                }
                $permissionStmt = $db->prepare("SELECT 1 FROM `stavo_permissions` WHERE `perm_key` = :pk LIMIT 1");
                $permissionStmt->execute([':pk' => $permissionKey]);
                if (!$permissionStmt->fetchColumn()) {
                    throw new InvalidArgumentException('Unbekannte Berechtigung.');
                }
                $targetStmt = $db->prepare("SELECT `id`, `username`, `role` FROM `stavo_users` WHERE `id` = :id LIMIT 1");
                $targetStmt->execute([':id' => $userId]);
                $targetUser = $targetStmt->fetch();
                if (!$targetUser) {
                    throw new InvalidArgumentException('Person nicht gefunden.');
                }
                if (!in_array($decision, ['inherit', 'allow', 'deny'], true)) {
                    throw new InvalidArgumentException('Ungültige Einzelberechtigung.');
                }
                if (
                    $decision === 'deny'
                    && strtolower((string) $targetUser['role']) === 'admin'
                    && $permissionKey === 'system.manage'
                ) {
                    throw new InvalidArgumentException('Einem Admin kann die Systemverwaltung nicht individuell entzogen werden.');
                }

                if ($decision === 'inherit') {
                    $db->prepare(
                        "DELETE FROM `stavo_user_permissions` WHERE `user_id` = :user_id AND `perm_key` = :perm_key"
                    )->execute([':user_id' => $userId, ':perm_key' => $permissionKey]);
                } else {
                    $db->prepare(
                        "INSERT INTO `stavo_user_permissions` (`user_id`, `perm_key`, `allowed`)
                         VALUES (:user_id, :perm_key, :allowed)
                         ON DUPLICATE KEY UPDATE `allowed` = VALUES(`allowed`)"
                    )->execute([
                        ':user_id' => $userId,
                        ':perm_key' => $permissionKey,
                        ':allowed' => $decision === 'allow' ? 1 : 0,
                    ]);
                }
                stavoWriteAuditLog($db, $currentUser, 'access.user.permission', 'user', (string) $targetUser['username'], $permissionKey . ': ' . $decision);
            } elseif ($action === 'delete_user_permission') {
                $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
                $permissionKey = $_POST['permission_key'] ?? '';
                if ($userId === false || !is_string($permissionKey)) {
                    throw new InvalidArgumentException('Ungültige Einzelberechtigung.');
                }
                $db->prepare(
                    "DELETE FROM `stavo_user_permissions` WHERE `user_id` = :user_id AND `perm_key` = :perm_key"
                )->execute([':user_id' => $userId, ':perm_key' => $permissionKey]);
                stavoWriteAuditLog($db, $currentUser, 'access.user.permission', 'user', (string) $userId, $permissionKey . ': inherit');
            } elseif ($action === 'delete_group') {
                $groupId = accessAdminGroupId();
                $group = accessAdminRequireGroup($db, $groupId);
                if ((int) $group['is_system'] === 1) {
                    throw new InvalidArgumentException('Vorgegebene Basisgruppen können nicht gelöscht werden.');
                }
                $db->beginTransaction();
                try {
                    foreach (['stavo_group_workspace_items', 'stavo_group_members', 'stavo_group_permissions'] as $tableName) {
                        $db->prepare('DELETE FROM `' . $tableName . '` WHERE `group_id` = :group_id')
                            ->execute([':group_id' => $groupId]);
                    }
                    $db->prepare("DELETE FROM `stavo_access_groups` WHERE `id` = :id")->execute([':id' => $groupId]);
                    stavoWriteAuditLog($db, $currentUser, 'access.group.delete', 'access_group', $groupId, (string) $group['name']);
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $e;
                }
            } else {
                throw new InvalidArgumentException('Unbekannte Aktion.');
            }

            header('Location: access_admin.php?status=' . ($action === 'delete_group' ? 'deleted' : 'saved'));
            exit;
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            error_log('STAVO access administration failed: ' . $e->getMessage());
            $errors[] = 'Änderung fehlgeschlagen. Bitte Datenbankzugriff prüfen und erneut versuchen.';
        }
    }
}

$users = $db->query("SELECT `id`, `username`, `role`, `active` FROM `stavo_users` ORDER BY `username`")->fetchAll();
$groups = $db->query(
    "SELECT g.`id`, g.`name`, g.`description`, g.`is_system`, COUNT(gm.`user_id`) AS `member_count`
     FROM `stavo_access_groups` g
     LEFT JOIN `stavo_group_members` gm ON gm.`group_id` = g.`id`
     GROUP BY g.`id`, g.`name`, g.`description`, g.`is_system`
     ORDER BY g.`is_system` DESC, g.`name`"
)->fetchAll();
$permissions = $db->query("SELECT `perm_key`, `description` FROM `stavo_permissions` ORDER BY `perm_key`")->fetchAll();
$memberMap = [];
foreach ($db->query("SELECT `group_id`, `user_id` FROM `stavo_group_members`")->fetchAll() as $membership) {
    $memberMap[(string) $membership['group_id']][(int) $membership['user_id']] = true;
}
$groupPermissionMap = [];
foreach ($db->query("SELECT `group_id`, `perm_key`, `allowed` FROM `stavo_group_permissions`")->fetchAll() as $groupPermission) {
    $groupPermissionMap[(string) $groupPermission['group_id']][(string) $groupPermission['perm_key']] = (int) $groupPermission['allowed'];
}
$userOverrides = $db->query(
    "SELECT up.`user_id`, up.`perm_key`, up.`allowed`, u.`username`
     FROM `stavo_user_permissions` up
     INNER JOIN `stavo_users` u ON u.`id` = up.`user_id`
     ORDER BY u.`username`, up.`perm_key`"
)->fetchAll();
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>STAVO · Gruppen und Zugriffsrechte</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .access-page { display:grid; gap:18px; padding-top:24px; padding-bottom:64px; }
    .access-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(280px,1fr)); gap:14px; }
    .access-card { margin:0; }
    .access-table-wrap { overflow-x:auto; }
    .access-table { width:100%; border-collapse:collapse; }
    .access-table th,.access-table td { padding:8px 10px; text-align:left; border-bottom:1px solid var(--stavo-line); vertical-align:middle; }
    .access-table th { color:var(--stavo-plum); font-size:.86rem; }
    .access-table select { min-width:130px; }
    .access-member-list { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:6px 12px; max-height:220px; overflow:auto; padding:8px; border:1px solid var(--stavo-line); border-radius:10px; }
    .access-member-list label { display:flex; gap:7px; align-items:center; font-size:.9rem; }
    .access-danger { border:1px solid #e6b7c0; background:#fff7f8; }
    .access-help { margin:0 0 14px; color:var(--stavo-muted); font-size:.9rem; }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="admin.php?tab=team">Team-Studio · Gruppenrechte</a>
    <nav aria-label="Gruppenverwaltung">
      <ul class="nav-list">
        <li><a href="admin.php?tab=team">Konten</a></li>
        <li><a href="admin.php?tab=system">Backup &amp; Migration</a></li>
        <li><a href="admin.php?logout=1">Abmelden</a></li>
      </ul>
    </nav>
  </div>
</header>
<main class="container access-page">
  <section class="hero">
    <div class="hero-card">
      <span class="hero-eyebrow">STAVO · Zugriffssteuerung</span>
      <h1>Gruppen und individuelle Rechte</h1>
      <p>Konten können mehreren Gruppen angehören. Gruppenrechte erlauben oder sperren Funktionen; eine individuelle Einstellung hat Vorrang. Bei widersprüchlichen Gruppenrechten gilt die Sperre.</p>
    </div>
  </section>
  <?php foreach ($notices as $notice): ?><div class="notice notice--ok"><?= accessAdminEscape($notice) ?></div><?php endforeach; ?>
  <?php foreach ($errors as $error): ?><div class="notice notice--err"><?= accessAdminEscape($error) ?></div><?php endforeach; ?>

  <section class="surface access-card">
    <h2>Neue Gruppe oder Arbeitsgemeinschaft</h2>
    <p class="access-help">Gruppen können auch eigene Personalrollen wie „Hausmeister“ abbilden. Für ein Konto mit „Eigene Personalrolle“ vergib hier nur die benötigten Rechte und füge es als Mitglied hinzu. Neue Gruppen erhalten außerdem einen privaten Bereich für Materialien, Aufgaben und Mitteilungen.</p>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= accessAdminEscape(accessAdminCsrfToken()) ?>">
      <input type="hidden" name="action" value="create_group">
      <div class="access-grid">
        <div class="field"><label for="group_name">Gruppenname</label><input id="group_name" name="group_name" maxlength="120" required></div>
        <div class="field"><label for="group_description">Beschreibung</label><input id="group_description" name="group_description" maxlength="255"></div>
      </div>
      <button class="btn" type="submit">Gruppe anlegen</button>
    </form>
  </section>

  <?php foreach ($groups as $group):
      $groupId = (string) $group['id'];
      $currentMembers = $memberMap[$groupId] ?? [];
      $currentPermissions = $groupPermissionMap[$groupId] ?? [];
  ?>
    <section class="surface access-card">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <h2 style="margin:0;"><?= accessAdminEscape((string) $group['name']) ?><?= (int) $group['is_system'] === 1 ? ' · Basisgruppe' : '' ?></h2>
        <span class="tag"><?= (int) $group['member_count'] ?> Mitglieder</span>
      </div>

      <form method="post" style="margin-top:14px;">
        <input type="hidden" name="csrf_token" value="<?= accessAdminEscape(accessAdminCsrfToken()) ?>">
        <input type="hidden" name="action" value="update_group">
        <input type="hidden" name="group_id" value="<?= accessAdminEscape($groupId) ?>">
        <div class="access-grid">
          <div class="field"><label>Gruppenname</label><input name="group_name" maxlength="120" value="<?= accessAdminEscape((string) $group['name']) ?>" required></div>
          <div class="field"><label>Beschreibung</label><input name="group_description" maxlength="255" value="<?= accessAdminEscape((string) $group['description']) ?>"></div>
        </div>
        <button class="btn btn-sm" type="submit">Gruppendaten speichern</button>
      </form>

      <h3>Mitglieder</h3>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= accessAdminEscape(accessAdminCsrfToken()) ?>">
        <input type="hidden" name="action" value="save_group_members">
        <input type="hidden" name="group_id" value="<?= accessAdminEscape($groupId) ?>">
        <div class="access-member-list">
          <?php foreach ($users as $user): ?>
            <label>
              <input type="checkbox" name="members[]" value="<?= (int) $user['id'] ?>" <?= isset($currentMembers[(int) $user['id']]) ? 'checked' : '' ?>>
              <?= accessAdminEscape((string) $user['username']) ?> <small>(<?= accessAdminEscape((string) $user['role']) ?>)</small>
            </label>
          <?php endforeach; ?>
        </div>
        <button class="btn btn-sm" style="margin-top:10px;" type="submit">Mitgliedschaften speichern</button>
      </form>

      <h3>Gruppenrechte</h3>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= accessAdminEscape(accessAdminCsrfToken()) ?>">
        <input type="hidden" name="action" value="save_group_permissions">
        <input type="hidden" name="group_id" value="<?= accessAdminEscape($groupId) ?>">
        <div class="access-table-wrap">
          <table class="access-table">
            <thead><tr><th>Funktion</th><th>Berechtigung</th></tr></thead>
            <tbody>
              <?php foreach ($permissions as $permission):
                  $permissionKey = (string) $permission['perm_key'];
                  $permissionValue = $currentPermissions[$permissionKey] ?? null;
                  $selectedPermission = $permissionValue === null ? 'inherit' : ($permissionValue === 1 ? 'allow' : 'deny');
              ?>
                <tr>
                  <td><strong><?= accessAdminEscape($permissionKey) ?></strong><br><small><?= accessAdminEscape((string) $permission['description']) ?></small></td>
                  <td><select name="permissions[<?= accessAdminEscape($permissionKey) ?>]">
                    <option value="inherit" <?= $selectedPermission === 'inherit' ? 'selected' : '' ?>>Keine Gruppenregel</option>
                    <option value="allow" <?= $selectedPermission === 'allow' ? 'selected' : '' ?>>Erlauben</option>
                    <option value="deny" <?= $selectedPermission === 'deny' ? 'selected' : '' ?>>Sperren</option>
                  </select></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <button class="btn" style="margin-top:12px;" type="submit">Gruppenrechte speichern</button>
      </form>

      <?php if ((int) $group['is_system'] !== 1): ?>
        <form method="post" class="access-danger" style="margin-top:14px;padding:12px;border-radius:10px;" data-confirm="Gruppe und alle Inhalte ihres privaten Bereichs löschen?">
          <input type="hidden" name="csrf_token" value="<?= accessAdminEscape(accessAdminCsrfToken()) ?>">
          <input type="hidden" name="action" value="delete_group">
          <input type="hidden" name="group_id" value="<?= accessAdminEscape($groupId) ?>">
          <button class="btn btn-sm btn-danger" type="submit">Gruppe löschen</button>
        </form>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>

  <section class="surface access-card">
    <h2>Individuelle Berechtigung für eine Person</h2>
    <p class="access-help">Diese Einstellung überschreibt Gruppen- und Basisrollenrechte nur für die gewählte Person. Bei „Gruppenbereiche ansehen/verwalten“ gilt die Einzelregel für alle Gruppenbereiche; für Zugriff auf einzelne Gruppen die Person stattdessen der Gruppe zuordnen und dort Rechte vergeben.</p>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= accessAdminEscape(accessAdminCsrfToken()) ?>">
      <input type="hidden" name="action" value="save_user_permission">
      <div class="access-grid">
        <div class="field"><label for="override_user">Person</label><select id="override_user" name="user_id" required><?php foreach ($users as $user): ?><option value="<?= (int) $user['id'] ?>"><?= accessAdminEscape((string) $user['username']) ?> (<?= accessAdminEscape((string) $user['role']) ?>)</option><?php endforeach; ?></select></div>
        <div class="field"><label for="override_permission">Funktion</label><select id="override_permission" name="permission_key" required><?php foreach ($permissions as $permission): ?><option value="<?= accessAdminEscape((string) $permission['perm_key']) ?>"><?= accessAdminEscape((string) $permission['perm_key']) ?> — <?= accessAdminEscape((string) $permission['description']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="override_decision">Individuelle Regel</label><select id="override_decision" name="decision"><option value="allow">Erlauben</option><option value="deny">Sperren</option><option value="inherit">Gruppen-/Basisrecht verwenden</option></select></div>
      </div>
      <button class="btn" type="submit">Einzelrecht speichern</button>
    </form>

    <?php if ($userOverrides !== []): ?>
      <h3>Gespeicherte Einzelrechte</h3>
      <div class="access-table-wrap">
        <table class="access-table">
          <thead><tr><th>Person</th><th>Funktion</th><th>Regel</th><th></th></tr></thead>
          <tbody>
            <?php foreach ($userOverrides as $override): ?>
              <tr>
                <td><?= accessAdminEscape((string) $override['username']) ?></td>
                <td><?= accessAdminEscape((string) $override['perm_key']) ?></td>
                <td><?= (int) $override['allowed'] === 1 ? 'Erlaubt' : 'Gesperrt' ?></td>
                <td><form method="post">
                  <input type="hidden" name="csrf_token" value="<?= accessAdminEscape(accessAdminCsrfToken()) ?>">
                  <input type="hidden" name="action" value="delete_user_permission">
                  <input type="hidden" name="user_id" value="<?= (int) $override['user_id'] ?>">
                  <input type="hidden" name="permission_key" value="<?= accessAdminEscape((string) $override['perm_key']) ?>">
                  <button class="btn btn-sm" type="submit">Aufheben</button>
                </form></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</main>
<script src="assets/security-ui.js" defer></script>
</body>
</html>
