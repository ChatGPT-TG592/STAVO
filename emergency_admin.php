<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();

if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

$db = stavoDb();
$savedAppVersion = stavoSyncAppVersion($db, STAVO_APP_VERSION);
$currentUser = isset($_SESSION['stavo_db_user']) && is_string($_SESSION['stavo_db_user'])
    ? strtolower(trim($_SESSION['stavo_db_user']))
    : '';
if ($currentUser === '') {
    header('Location: admin.php');
    exit;
}
if (!stavoHasPermission($db, $currentUser, 'emergency.manage') && !stavoHasPermission($db, $currentUser, 'system.manage')) {
    http_response_code(403);
    exit('Keine Berechtigung zum Verwalten des Notfall-Lageboards.');
}
$settingsStmt = $db->prepare("SELECT `meta_value` FROM `stavo_meta` WHERE `meta_key` = 'settings' LIMIT 1");
$settingsStmt->execute();
$settingsRaw = $settingsStmt->fetchColumn();
$schoolSettings = is_string($settingsRaw) ? json_decode($settingsRaw, true) : [];
$schoolSettings = is_array($schoolSettings) ? $schoolSettings : [];
$schoolRegions = stavoSchoolRegionOptions((string) ($schoolSettings['school_country'] ?? 'DE'));
$schoolRegionCode = is_string($schoolSettings['school_region'] ?? null) ? $schoolSettings['school_region'] : '';
$schoolRegionLabel = $schoolRegions[$schoolRegionCode] ?? 'Nicht konfiguriert';
$monitorAlarmTypes = [
    'fire' => ['label' => 'Feueralarm', 'title' => 'FEUERALARM', 'confirmation' => 'FEUERALARM AUSLÖSEN'],
    'threat' => ['label' => 'Amok-/Gefahrenlage', 'title' => 'AMOK-/GEFAHRENLAGE', 'confirmation' => 'GEFAHRENLAGE AUSLÖSEN'],
    'medical' => ['label' => 'Medizinischer Alarm', 'title' => 'MEDIZINISCHER ALARM', 'confirmation' => 'MEDIZINISCHEN ALARM AUSLÖSEN'],
];
$approvedPlansStmt = $db->prepare(
    "SELECT `id`, `situation`, `title`, `official_source`
     FROM `stavo_emergency_plans`
     WHERE `status` = 'approved' AND `school_region` = :region
     ORDER BY `situation`, `title`"
);
$approvedPlansStmt->execute([':region' => $schoolRegionCode]);
$approvedPlans = $approvedPlansStmt->fetchAll();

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
$redirectStatus = 'saved';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf) || !hash_equals(emergencyBoardCsrfToken(), $csrf)) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        try {
            $action = $_POST['action'] ?? '';
            if ($action === 'activate_monitor_alarm') {
                if (!isset($schoolRegions[$schoolRegionCode])) {
                    throw new InvalidArgumentException('Bitte zuerst die Schulregion in Team-Studio → Design & Texte festlegen.');
                }
                $alarmType = emergencyBoardText('alarm_type', 24, true);
                if (!isset($monitorAlarmTypes[$alarmType])) {
                    throw new InvalidArgumentException('Ungültige Alarmart.');
                }
                $confirmation = $_POST['alarm_confirmation'] ?? '';
                if (!is_string($confirmation) || $confirmation !== $monitorAlarmTypes[$alarmType]['confirmation']) {
                    throw new InvalidArgumentException('Die Bestätigung stimmt nicht mit der ausgewählten Alarmart überein.');
                }
                $area = emergencyBoardText('affected_area', 160);
                $message = emergencyBoardText('board_message', 3000, true);
                $id = bin2hex(random_bytes(16));
                $db->beginTransaction();
                try {
                    $db->prepare(
                        "INSERT INTO `stavo_emergency_incidents`
                         (`id`, `title`, `status`, `severity`, `affected_area`, `summary`, `coordinator`, `created_by`)
                         VALUES (:id, :title, 'active', 'critical', :area, :message, '', :created_by)"
                    )->execute([
                        ':id' => $id,
                        ':title' => $monitorAlarmTypes[$alarmType]['title'],
                        ':area' => $area,
                        ':message' => $message,
                        ':created_by' => $currentUser,
                    ]);
                    $db->prepare(
                        "INSERT INTO `stavo_emergency_updates`
                         (`id`, `incident_id`, `status`, `severity`, `message`, `created_by`)
                         VALUES (:id, :incident_id, 'active', 'critical', :message, :created_by)"
                    )->execute([
                        ':id' => bin2hex(random_bytes(16)),
                        ':incident_id' => $id,
                        ':message' => $message,
                        ':created_by' => $currentUser,
                    ]);
                    stavoWriteAuditLog($db, $currentUser, 'emergency.monitor_alarm.activate', 'emergency_incident', $id, $alarmType . ' · ' . $area);
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $e;
                }
                $redirectStatus = 'alarm_activated';
            } elseif ($action === 'create_incident') {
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
                    $planStmt = $db->prepare("SELECT `id` FROM `stavo_emergency_plans` WHERE `id` = :id AND `status` = 'approved' AND `school_region` = :region LIMIT 1");
                    $planStmt->execute([':id' => $planId, ':region' => $schoolRegionCode]);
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
                        "INSERT INTO `stavo_emergency_incidents`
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
                        "INSERT INTO `stavo_emergency_updates`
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
                    stavoWriteAuditLog($db, $currentUser, 'emergency.incident.create', 'emergency_incident', $id, $title);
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
                if ($status === 'active' && in_array($severity, ['warning', 'critical'], true)) {
                    $activationConfirmation = $_POST['activation_confirmation'] ?? '';
                    if (!is_string($activationConfirmation) || $activationConfirmation !== 'ALARM AKTIVIEREN') {
                        throw new InvalidArgumentException('Zum Anzeigen auf dem Monitor muss die Aktivierung mit „ALARM AKTIVIEREN“ bestätigt werden.');
                    }
                }
                $planId = $_POST['plan_id'] ?? '';
                if (!is_string($planId)) {
                    throw new InvalidArgumentException('Ungültiger Notfallplan.');
                }
                if ($planId !== '') {
                    if (!preg_match('/^[a-f0-9]{32}$/', $planId)) {
                        throw new InvalidArgumentException('Ungültiger Notfallplan.');
                    }
                    $planStmt = $db->prepare("SELECT `id` FROM `stavo_emergency_plans` WHERE `id` = :id AND `status` = 'approved' AND `school_region` = :region LIMIT 1");
                    $planStmt->execute([':id' => $planId, ':region' => $schoolRegionCode]);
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
                    $incidentStmt = $db->prepare("SELECT `id` FROM `stavo_emergency_incidents` WHERE `id` = :id LIMIT 1 FOR UPDATE");
                    $incidentStmt->execute([':id' => $id]);
                    if (!$incidentStmt->fetchColumn()) {
                        throw new InvalidArgumentException('Der Lage-Eintrag wurde nicht gefunden.');
                    }
                    $updateStmt = $db->prepare(
                        "INSERT INTO `stavo_emergency_updates`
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
                        "UPDATE `stavo_emergency_incidents`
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
                    stavoWriteAuditLog($db, $currentUser, 'emergency.incident.update', 'emergency_incident', $id, $status . ': ' . $message);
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

            header('Location: emergency_admin.php?status=' . $redirectStatus);
            exit;
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            error_log('STAVO emergency board failed: ' . $e->getMessage());
            $errors[] = 'Speichern fehlgeschlagen. Bitte Datenbankzugriff prüfen und erneut versuchen.';
        }
    }
}

$incidents = $db->query(
    "SELECT i.`id`, i.`title`, i.`status`, i.`severity`, i.`affected_area`, i.`summary`, i.`coordinator`, i.`plan_id`,
            i.`created_by`, i.`created_at`, i.`updated_at`, i.`resolved_at`, p.`title` AS `plan_title`
     FROM `stavo_emergency_incidents` i
     LEFT JOIN `stavo_emergency_plans` p ON p.`id` = i.`plan_id`
     ORDER BY CASE WHEN i.`status` = 'resolved' THEN 1 ELSE 0 END, i.`updated_at` DESC
     LIMIT 50"
)->fetchAll();
$updatesByIncident = [];
if ($incidents !== []) {
    $incidentIds = array_column($incidents, 'id');
    $placeholders = implode(', ', array_fill(0, count($incidentIds), '?'));
    $updateStmt = $db->prepare(
        "SELECT `incident_id`, `status`, `severity`, `message`, `created_by`, `created_at`
         FROM `stavo_emergency_updates`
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
  <title>STAVO · Notfall-Lageboard (v<?= emergencyBoardEscape($savedAppVersion) ?>)</title>
  <link rel="stylesheet" href="assets/style.css">
  <link rel="stylesheet" href="assets/emergency.css">
  <style>
    .monitor-alarm-launch { border:2px solid #a1203d; box-shadow:0 12px 32px rgba(125,21,43,.12); }
    .monitor-alarm-warning { padding:12px 14px; border-left:4px solid #a1203d; border-radius:8px; background:#fff1f3; color:#721b2c; font-weight:600; }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="admin.php">STAVO · Notfall-Lageboard · v<?= emergencyBoardEscape($savedAppVersion) ?></a>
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
      <p class="emergency-intro">Schulregion: <strong><?= emergencyBoardEscape($schoolRegionLabel) ?></strong>. Schulweite Übersicht für Lage, Zuständigkeit und freigegebene Notfallpläne. Nur von der Schule eingetragene und freigegebene Abläufe werden als offizielle Planinhalte angezeigt.</p>
    </div>
  </section>
  <?php if ($statusNotice === 'saved'): ?><div class="notice notice--ok">Lageeintrag gespeichert.</div><?php elseif ($statusNotice === 'alarm_activated'): ?><div class="notice notice--ok">Monitor-Alarm aktiviert und protokolliert. Es wurde keine Sirene oder andere Alarmtechnik ausgelöst.</div><?php endif; ?>
  <?php foreach ($errors as $error): ?><div class="notice notice--err"><?= emergencyBoardEscape($error) ?></div><?php endforeach; ?>

  <section class="surface emergency-section monitor-alarm-launch">
    <h2>Alarm auf Monitor-Boards anzeigen</h2>
    <p class="monitor-alarm-warning">Diese Funktion setzt ausschließlich eine hervorgehobene Anzeige auf den STAVO-Monitor-Boards. Sie alarmiert keine Sirenen, Lautsprecher, Leitstelle oder Rettungsdienste. Der Hinweis ist auf den Boards sichtbar: keine Namen oder vertraulichen/personenbezogenen Angaben eintragen. Für einen echten Notfall zusätzlich immer die offiziellen schulischen Alarmwege verwenden.</p>
    <form method="post" id="monitorAlarmForm" data-confirm="Diesen Alarm jetzt auf den Monitor-Boards der Schule anzeigen?">
      <input type="hidden" name="csrf_token" value="<?= emergencyBoardEscape(emergencyBoardCsrfToken()) ?>">
      <input type="hidden" name="action" value="activate_monitor_alarm">
      <div class="emergency-grid">
        <div class="field">
          <label for="monitor_alarm_type">Alarmart</label>
          <select id="monitor_alarm_type" name="alarm_type" required>
            <?php foreach ($monitorAlarmTypes as $type => $alarm): ?>
              <option value="<?= emergencyBoardEscape($type) ?>"><?= emergencyBoardEscape($alarm['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field"><label for="monitor_alarm_area">Betroffener Bereich (optional, ohne Namen)</label><input id="monitor_alarm_area" name="affected_area" maxlength="160"></div>
      </div>
      <div class="field">
        <label for="monitor_alarm_message">Von der Schule bestätigter Hinweis für den Monitor</label>
        <textarea id="monitor_alarm_message" name="board_message" rows="3" maxlength="3000" required></textarea>
      </div>
      <div class="field">
        <label for="monitor_alarm_confirmation">Bestätigung eingeben: <strong id="monitorAlarmPhrase"></strong></label>
        <input id="monitor_alarm_confirmation" name="alarm_confirmation" type="text" autocomplete="off" required>
      </div>
      <div class="emergency-form-actions"><button class="btn btn-danger" type="submit">Monitor-Alarm auslösen</button></div>
    </form>
  </section>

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
          <article class="emergency-card">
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
            <details class="emergency-update-details">
              <summary>Verlauf aktualisieren</summary>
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
                  <div class="field"><label for="activation_confirmation_<?= emergencyBoardEscape($incidentId) ?>">Bei aktiver Warnung oder kritischer Lage: <strong>ALARM AKTIVIEREN</strong> eingeben</label><input id="activation_confirmation_<?= emergencyBoardEscape($incidentId) ?>" name="activation_confirmation" type="text" autocomplete="off"></div>
                </div>
                <div class="emergency-form-actions"><button class="btn btn-sm" type="submit">Verlauf ergänzen</button></div>
              </form>
            </details>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</main>
<script nonce="<?= stavoCspNonce() ?>">
  const monitorAlarmTypes = <?= json_encode(array_map(static function (array $alarm): string {
      return $alarm['confirmation'];
  }, $monitorAlarmTypes), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const monitorAlarmTypeSelect = document.getElementById('monitor_alarm_type');
  const monitorAlarmPhrase = document.getElementById('monitorAlarmPhrase');
  const updateMonitorAlarmPhrase = () => {
    monitorAlarmPhrase.textContent = monitorAlarmTypes[monitorAlarmTypeSelect.value] || '';
  };
  monitorAlarmTypeSelect.addEventListener('change', updateMonitorAlarmPhrase);
  updateMonitorAlarmPhrase();
</script>
<script src="assets/security-ui.js" defer></script>
</body>
</html>
