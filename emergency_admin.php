<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();
$savedAppVersion = mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);
$currentUser = isset($_SESSION['mosaic_db_user']) && is_string($_SESSION['mosaic_db_user'])
    ? strtolower(trim($_SESSION['mosaic_db_user']))
    : '';
if ($currentUser === '') {
    header('Location: admin.php');
    exit;
}
if (!mosaicHasPermission($db, $currentUser, 'system.manage')) {
    http_response_code(403);
    exit('Keine Berechtigung zum Verwalten des Notfall-Lageboards.');
}
$approvedPlans = $db->query(
    "SELECT `id`, `situation`, `title`, `official_source`
     FROM `mosaic_emergency_plans`
     WHERE `status` = 'approved'
     ORDER BY `situation`, `title`"
)->fetchAll();

function emergencyBoardEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function emergencyBoardCsrfToken(): string
{
    if (empty($_SESSION['emergency_board_csrf'])) {
        $_SESSION['emergency_board_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['emergency_board_csrf'];
}

function emergencyBoardText(string $key, int $maxLength, bool $required = false): string
{
    $rawValue = $_POST[$key] ?? '';
    if (!is_string($rawValue)) {
        throw new InvalidArgumentException('Ungültige Eingabe.');
    }
    $value = trim($rawValue);
    if (($required && $value === '') || mb_strlen($value, 'UTF-8') > $maxLength) {
        throw new InvalidArgumentException('Bitte Pflichtfelder ausfüllen und die erlaubte Textlänge beachten.');
    }
    return $value;
}

$statusLabels = [
    'prepared' => 'Vorbereitung',
    'active' => 'Aktiv',
    'resolved' => 'Abgeschlossen',
];
$severityLabels = [
    'information' => 'Information',
    'warning' => 'Erhöhte Aufmerksamkeit',
    'critical' => 'Kritisch',
];
$errors = [];
$statusNotice = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf) || !hash_equals(emergencyBoardCsrfToken(), $csrf)) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        try {
            $action = $_POST['action'] ?? '';
            if ($action === 'create_incident') {
                $title = emergencyBoardText('title', 160, true);
                $severity = emergencyBoardText('severity', 16, true);
                if (!array_key_exists($severity, $severityLabels)) {
                    throw new InvalidArgumentException('Ungültige Einstufung.');
                }
                $area = emergencyBoardText('affected_area', 160);
                $summary = emergencyBoardText('summary', 5000, true);
                $coordinator = emergencyBoardText('coordinator', 120);
                $message = emergencyBoardText('update_message', 3000, true);
                $planId = $_POST['plan_id'] ?? '';
                if (!is_string($planId)) {
                    throw new InvalidArgumentException('Ungültiger Notfallplan.');
                }
                if ($planId !== '') {
                    if (!preg_match('/^[a-f0-9]{32}$/', $planId)) {
                        throw new InvalidArgumentException('Ungültiger Notfallplan.');
                    }
                    $planStmt = $db->prepare("SELECT `id` FROM `mosaic_emergency_plans` WHERE `id` = :id AND `status` = 'approved' LIMIT 1");
                    $planStmt->execute([':id' => $planId]);
                    if (!$planStmt->fetchColumn()) {
                        throw new InvalidArgumentException('Der ausgewählte Notfallplan ist nicht freigegeben.');
                    }
                } else {
                    $planId = null;
                }
                $id = bin2hex(random_bytes(16));
                $db->beginTransaction();
                try {
                    $incidentStmt = $db->prepare(
                        "INSERT INTO `mosaic_emergency_incidents`
                         (`id`, `title`, `status`, `severity`, `affected_area`, `summary`, `coordinator`, `plan_id`, `created_by`)
                         VALUES (:id, :title, 'prepared', :severity, :area, :summary, :coordinator, :plan_id, :created_by)"
                    );
                    $incidentStmt->execute([
                        ':id' => $id,
                        ':title' => $title,
                        ':severity' => $severity,
                        ':area' => $area,
                        ':summary' => $summary,
                        ':coordinator' => $coordinator,
                        ':plan_id' => $planId,
                        ':created_by' => $currentUser,
                    ]);
                    $updateStmt = $db->prepare(
                        "INSERT INTO `mosaic_emergency_updates`
                         (`id`, `incident_id`, `status`, `severity`, `message`, `created_by`)
                         VALUES (:id, :incident_id, 'prepared', :severity, :message, :created_by)"
                    );
                    $updateStmt->execute([
                        ':id' => bin2hex(random_bytes(16)),
                        ':incident_id' => $id,
                        ':severity' => $severity,
                        ':message' => $message,
                        ':created_by' => $currentUser,
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'emergency.incident.create', 'emergency_incident', $id, $title);
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $e;
                }
            } elseif ($action === 'add_update') {
                $id = $_POST['incident_id'] ?? '';
                if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/', $id)) {
                    throw new InvalidArgumentException('Ungültiger Lage-Eintrag.');
                }
                $status = emergencyBoardText('incident_status', 16, true);
                if (!array_key_exists($status, $statusLabels)) {
                    throw new InvalidArgumentException('Ungültiger Status.');
                }
                $severity = emergencyBoardText('incident_severity', 16, true);
                if (!array_key_exists($severity, $severityLabels)) {
                    throw new InvalidArgumentException('Ungültige Einstufung.');
                }
                $planId = $_POST['plan_id'] ?? '';
                if (!is_string($planId)) {
                    throw new InvalidArgumentException('Ungültiger Notfallplan.');
                }
                if ($planId !== '') {
                    if (!preg_match('/^[a-f0-9]{32}$/', $planId)) {
                        throw new InvalidArgumentException('Ungültiger Notfallplan.');
                    }
                    $planStmt = $db->prepare("SELECT `id` FROM `mosaic_emergency_plans` WHERE `id` = :id AND `status` = 'approved' LIMIT 1");
                    $planStmt->execute([':id' => $planId]);
                    if (!$planStmt->fetchColumn()) {
                        throw new InvalidArgumentException('Der ausgewählte Notfallplan ist nicht freigegeben.');
                    }
                } else {
                    $planId = null;
                }
                $coordinator = emergencyBoardText('coordinator', 120);
                $message = emergencyBoardText('update_message', 3000, true);
                $db->beginTransaction();
                try {
                    $incidentStmt = $db->prepare("SELECT `id` FROM `mosaic_emergency_incidents` WHERE `id` = :id LIMIT 1 FOR UPDATE");
                    $incidentStmt->execute([':id' => $id]);
                    if (!$incidentStmt->fetchColumn()) {
                        throw new InvalidArgumentException('Der Lage-Eintrag wurde nicht gefunden.');
                    }
                    $updateStmt = $db->prepare(
                        "INSERT INTO `mosaic_emergency_updates`
                         (`id`, `incident_id`, `status`, `severity`, `message`, `created_by`)
                         VALUES (:id, :incident_id, :status, :severity, :message, :created_by)"
                    );
                    $updateStmt->execute([
                        ':id' => bin2hex(random_bytes(16)),
                        ':incident_id' => $id,
                        ':status' => $status,
                        ':severity' => $severity,
                        ':message' => $message,
                        ':created_by' => $currentUser,
                    ]);
                    $saveStmt = $db->prepare(
                        "UPDATE `mosaic_emergency_incidents`
                         SET `status` = :status, `severity` = :severity,
                             `coordinator` = :coordinator, `plan_id` = :plan_id,
                             `resolved_at` = CASE WHEN :resolved_status = 'resolved' THEN CURRENT_TIMESTAMP ELSE NULL END
                         WHERE `id` = :id"
                    );
                    $saveStmt->execute([
                        ':status' => $status,
                        ':severity' => $severity,
                        ':coordinator' => $coordinator,
                        ':plan_id' => $planId,
                        ':resolved_status' => $status,
                        ':id' => $id,
                    ]);
                    mosaicWriteAuditLog($db, $currentUser, 'emergency.incident.update', 'emergency_incident', $id, $status . ': ' . $message);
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

            header('Location: emergency_admin.php?status=saved');
            exit;
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Mosaic emergency board failed: ' . $e->getMessage());
            $errors[] = 'Speichern fehlgeschlagen. Bitte Datenbankzugriff prüfen und erneut versuchen.';
        }
    }
}

$incidents = $db->query(
    "SELECT i.`id`, i.`title`, i.`status`, i.`severity`, i.`affected_area`, i.`summary`, i.`coordinator`, i.`plan_id`,
            i.`created_by`, i.`created_at`, i.`updated_at`, i.`resolved_at`, p.`title` AS `plan_title`
     FROM `mosaic_emergency_incidents` i
     LEFT JOIN `mosaic_emergency_plans` p ON p.`id` = i.`plan_id`
     ORDER BY CASE WHEN i.`status` = 'resolved' THEN 1 ELSE 0 END, i.`updated_at` DESC
     LIMIT 50"
)->fetchAll();
$updatesByIncident = [];
if ($incidents !== []) {
    $incidentIds = array_column($incidents, 'id');
    $placeholders = implode(', ', array_fill(0, count($incidentIds), '?'));
    $updateStmt = $db->prepare(
        "SELECT `incident_id`, `status`, `severity`, `message`, `created_by`, `created_at`
         FROM `mosaic_emergency_updates`
         WHERE `incident_id` IN (" . $placeholders . ")
         ORDER BY `created_at` DESC
         LIMIT 500"
    );
    $updateStmt->execute($incidentIds);
    foreach ($updateStmt->fetchAll() as $update) {
        $incidentId = (string) $update['incident_id'];
        if (count($updatesByIncident[$incidentId] ?? []) < 6) {
            $updatesByIncident[$incidentId][] = $update;
        }
    }
}
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Notfall-Lageboard (v<?= emergencyBoardEscape($savedAppVersion) ?>)</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .emergency-page { display:grid; gap:18px; padding-top:24px; padding-bottom:64px; }
    .emergency-page .hero-card { margin:0; }
    .emergency-section h2 { margin:0 0 14px; color:var(--mosaic-plum); font-size:1.2rem; }
    .emergency-intro,.emergency-muted { color:var(--mosaic-muted); }
    .emergency-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:14px; }
    .emergency-grid .field { margin:0; }
    .emergency-form-actions { margin-top:14px; }
    .emergency-warning { padding:10px 12px; border-left:4px solid #d59a2a; border-radius:8px; background:#fff7e6; color:#5c3b00; }
    .emergency-list { display:grid; gap:14px; }
    .emergency-card { min-width:0; }
    .emergency-card-head { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap; }
    .emergency-card h3 { margin:0; color:var(--mosaic-plum); font-size:1.1rem; }
    .emergency-badges { display:flex; flex-wrap:wrap; gap:6px; }
    .emergency-badge { display:inline-block; padding:4px 9px; border-radius:999px; background:#f4e8f0; color:var(--mosaic-wine); font-size:.78rem; font-weight:700; }
    .emergency-badge--active { background:#fff0d6; color:#754700; }
    .emergency-badge--resolved { background:#e8f4ec; color:#245d38; }
    .emergency-badge--critical { background:#fff0f3; color:#7d152b; }
    .emergency-meta { display:flex; flex-wrap:wrap; gap:6px 16px; margin:10px 0; color:var(--mosaic-muted); font-size:.88rem; }
    .emergency-summary { white-space:normal; overflow-wrap:anywhere; }
    .emergency-timeline { display:grid; gap:8px; margin:14px 0; padding:0; list-style:none; }
    .emergency-timeline li { padding:10px 12px; border-left:3px solid var(--mosaic-line); border-radius:0 8px 8px 0; background:#fcfafc; }
    .emergency-timeline time { display:block; margin-bottom:4px; color:var(--mosaic-muted); font-size:.8rem; }
    .emergency-update-form { padding-top:14px; border-top:1px solid var(--mosaic-line); }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="admin.php">Team-Studio · Notfall-Lageboard · v<?= emergencyBoardEscape($savedAppVersion) ?></a>
    <nav aria-label="Notfall-Lageboard-Navigation">
      <ul class="nav-list">
        <li><a href="admin.php">Team-Studio</a></li>
        <li><a href="emergency_plans_admin.php">Notfallpläne</a></li>
        <li><a href="emergency_display.php">Mitarbeiter-Lagebild</a></li>
        <li><a href="admin.php?tab=system">Backup &amp; Migration</a></li>
        <li><a href="admin.php?logout=1">Abmelden</a></li>
      </ul>
    </nav>
  </div>
</header>
<main class="container emergency-page">
  <section class="hero">
    <div class="hero-card">
      <span class="hero-eyebrow">Intern · Team-Studio</span>
      <h1>Notfall-Lageboard</h1>
      <p class="emergency-intro">Schulweite Übersicht für Lage, Zuständigkeit und freigegebene Notfallpläne. Nur von der Schule eingetragene und freigegebene Abläufe werden als offizielle Planinhalte angezeigt.</p>
    </div>
  </section>
  <?php if ($statusNotice === 'saved'): ?><div class="notice notice--ok">Lageeintrag gespeichert.</div><?php endif; ?>
  <?php foreach ($errors as $error): ?><div class="notice notice--err"><?= emergencyBoardEscape($error) ?></div><?php endforeach; ?>

  <section class="surface emergency-section">
    <h2>Neue Lage erfassen</h2>
    <p class="emergency-warning">Dieses Board ergänzt die schulischen Alarm- und Notfallabläufe, ersetzt sie aber nicht. Keine personenbezogenen oder vertraulichen Details eintragen. Falls kein freigegebener Plan passt, immer den offiziellen Schulweg nutzen.</p>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= emergencyBoardEscape(emergencyBoardCsrfToken()) ?>">
      <input type="hidden" name="action" value="create_incident">
      <div class="emergency-grid">
        <div class="field"><label for="incident_title">Titel</label><input id="incident_title" name="title" maxlength="160" required></div>
        <div class="field"><label for="incident_severity">Einstufung</label><select id="incident_severity" name="severity"><?php foreach ($severityLabels as $key => $label): ?><option value="<?= emergencyBoardEscape($key) ?>"><?= emergencyBoardEscape($label) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="incident_area">Betroffener Bereich</label><input id="incident_area" name="affected_area" maxlength="160" placeholder="z. B. Gebäudeabschnitt oder Betrieb"></div>
        <div class="field"><label for="incident_coordinator">Zuständigkeit</label><input id="incident_coordinator" name="coordinator" maxlength="120" placeholder="Funktion oder Team"></div>
        <div class="field"><label for="incident_plan">Freigegebener Notfallplan</label><select id="incident_plan" name="plan_id"><option value="">Kein Plan zugeordnet</option><?php foreach ($approvedPlans as $plan): ?><option value="<?= emergencyBoardEscape((string) $plan['id']) ?>"><?= emergencyBoardEscape((string) $plan['situation']) ?> · <?= emergencyBoardEscape((string) $plan['title']) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="field"><label for="incident_summary">Lagebeschreibung</label><textarea id="incident_summary" name="summary" rows="3" maxlength="5000" required></textarea></div>
      <div class="field"><label for="incident_first_update">Erste Maßnahme / aktueller Stand</label><textarea id="incident_first_update" name="update_message" rows="2" maxlength="3000" required></textarea></div>
      <div class="emergency-form-actions"><button class="btn" type="submit">Lageeintrag anlegen</button></div>
    </form>
  </section>

  <section class="surface emergency-section">
    <h2>Lageübersicht</h2>
    <?php if ($incidents === []): ?>
      <p class="emergency-muted">Es sind noch keine Lageeinträge vorhanden.</p>
    <?php else: ?>
      <div class="emergency-list">
        <?php foreach ($incidents as $incident): ?>
          <?php
          $incidentId = (string) $incident['id'];
          $incidentStatus = (string) $incident['status'];
          $incidentSeverity = (string) $incident['severity'];
          ?>
          <article class="surface emergency-card">
            <div class="emergency-card-head">
              <h3><?= emergencyBoardEscape((string) $incident['title']) ?></h3>
              <div class="emergency-badges">
                <span class="emergency-badge <?= $incidentStatus === 'active' ? 'emergency-badge--active' : ($incidentStatus === 'resolved' ? 'emergency-badge--resolved' : '') ?>"><?= emergencyBoardEscape($statusLabels[$incidentStatus] ?? 'Unbekannt') ?></span>
                <span class="emergency-badge <?= $incidentSeverity === 'critical' ? 'emergency-badge--critical' : '' ?>"><?= emergencyBoardEscape($severityLabels[$incidentSeverity] ?? 'Unbekannt') ?></span>
              </div>
            </div>
            <div class="emergency-meta">
              <?php if ((string) $incident['affected_area'] !== ''): ?><span>Bereich: <?= emergencyBoardEscape((string) $incident['affected_area']) ?></span><?php endif; ?>
              <?php if ((string) $incident['coordinator'] !== ''): ?><span>Zuständig: <?= emergencyBoardEscape((string) $incident['coordinator']) ?></span><?php endif; ?>
              <?php if ((string) ($incident['plan_title'] ?? '') !== ''): ?><span>Plan: <?= emergencyBoardEscape((string) $incident['plan_title']) ?></span><?php else: ?><span class="emergency-warning">Kein freigegebener Notfallplan zugeordnet</span><?php endif; ?>
              <span>Angelegt von <?= emergencyBoardEscape((string) $incident['created_by']) ?> · <?= emergencyBoardEscape((string) $incident['created_at']) ?></span>
            </div>
            <p class="emergency-summary"><?= nl2br(emergencyBoardEscape((string) $incident['summary'])) ?></p>
            <?php $timeline = $updatesByIncident[$incidentId] ?? []; ?>
            <?php if ($timeline !== []): ?>
              <h4>Verlauf</h4>
              <ol class="emergency-timeline">
                <?php foreach ($timeline as $update): ?>
                  <li>
                    <time><?= emergencyBoardEscape((string) $update['created_at']) ?> · <?= emergencyBoardEscape($statusLabels[(string) $update['status']] ?? 'Unbekannt') ?> · <?= emergencyBoardEscape($severityLabels[(string) $update['severity']] ?? 'Unbekannt') ?> · <?= emergencyBoardEscape((string) $update['created_by']) ?></time>
                    <?= nl2br(emergencyBoardEscape((string) $update['message'])) ?>
                  </li>
                <?php endforeach; ?>
              </ol>
            <?php endif; ?>
            <form method="post" class="emergency-update-form">
              <input type="hidden" name="csrf_token" value="<?= emergencyBoardEscape(emergencyBoardCsrfToken()) ?>">
              <input type="hidden" name="action" value="add_update">
              <input type="hidden" name="incident_id" value="<?= emergencyBoardEscape($incidentId) ?>">
              <div class="emergency-grid">
                <div class="field"><label for="status_<?= emergencyBoardEscape($incidentId) ?>">Status</label><select id="status_<?= emergencyBoardEscape($incidentId) ?>" name="incident_status"><?php foreach ($statusLabels as $key => $label): ?><option value="<?= emergencyBoardEscape($key) ?>" <?= $incidentStatus === $key ? 'selected' : '' ?>><?= emergencyBoardEscape($label) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="severity_<?= emergencyBoardEscape($incidentId) ?>">Einstufung</label><select id="severity_<?= emergencyBoardEscape($incidentId) ?>" name="incident_severity"><?php foreach ($severityLabels as $key => $label): ?><option value="<?= emergencyBoardEscape($key) ?>" <?= $incidentSeverity === $key ? 'selected' : '' ?>><?= emergencyBoardEscape($label) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="coordinator_<?= emergencyBoardEscape($incidentId) ?>">Zuständigkeit</label><input id="coordinator_<?= emergencyBoardEscape($incidentId) ?>" name="coordinator" maxlength="120" value="<?= emergencyBoardEscape((string) $incident['coordinator']) ?>"></div>
                <div class="field"><label for="plan_<?= emergencyBoardEscape($incidentId) ?>">Freigegebener Notfallplan</label><select id="plan_<?= emergencyBoardEscape($incidentId) ?>" name="plan_id"><option value="">Kein Plan zugeordnet</option><?php foreach ($approvedPlans as $plan): ?><option value="<?= emergencyBoardEscape((string) $plan['id']) ?>" <?= (string) ($incident['plan_id'] ?? '') === (string) $plan['id'] ? 'selected' : '' ?>><?= emergencyBoardEscape((string) $plan['situation']) ?> · <?= emergencyBoardEscape((string) $plan['title']) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="update_<?= emergencyBoardEscape($incidentId) ?>">Neuer Stand / Maßnahme</label><textarea id="update_<?= emergencyBoardEscape($incidentId) ?>" name="update_message" rows="2" maxlength="3000" required></textarea></div>
              </div>
              <div class="emergency-form-actions"><button class="btn btn-sm" type="submit">Verlauf ergänzen</button></div>
            </form>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
