<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();

if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

$db = stavoDb();
$savedAppVersion = stavoSyncAppVersion($db, STAVO_APP_VERSION);
$currentUser = '';
$currentSessionKey = '';
foreach (['stavo_teacher_user', 'stavo_db_user'] as $sessionKey) {
    if (isset($_SESSION[$sessionKey]) && is_string($_SESSION[$sessionKey]) && trim($_SESSION[$sessionKey]) !== '') {
        $currentUser = strtolower(trim($_SESSION[$sessionKey]));
        $currentSessionKey = $sessionKey;
        break;
    }
}
if ($currentUser === '') {
    header('Location: teachers.php');
    exit;
}
if (!stavoHasPermission($db, $currentUser, 'emergency.view')) {
    http_response_code(403);
    exit('Keine Berechtigung für das Mitarbeiter-Lagebild.');
}
header('Cache-Control: no-store, private, max-age=0');
$logoutUrl = $currentSessionKey === 'stavo_db_user' ? 'admin.php?logout=1' : 'teachers.php?logout=1';
$settingsStmt = $db->prepare("SELECT `meta_value` FROM `stavo_meta` WHERE `meta_key` = 'settings' LIMIT 1");
$settingsStmt->execute();
$settingsRaw = $settingsStmt->fetchColumn();
$schoolSettings = is_string($settingsRaw) ? json_decode($settingsRaw, true) : [];
$schoolSettings = is_array($schoolSettings) ? $schoolSettings : [];
$schoolRegionCode = is_string($schoolSettings['school_region'] ?? null) ? $schoolSettings['school_region'] : '';

function emergencyDisplayEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$plansStmt = $db->prepare(
    "SELECT `situation`, `title`, `official_source`, `purpose`, `procedure_text`, `communication`, `approved_by`, `approved_at`
     FROM `stavo_emergency_plans`
     WHERE `status` = 'approved' AND `school_region` = :region
     ORDER BY `situation`, `title`"
);
$plansStmt->execute([':region' => $schoolRegionCode]);
$plans = $plansStmt->fetchAll();
$incidentsStmt = $db->prepare(
    "SELECT i.`id`, i.`title`, i.`status`, i.`severity`, i.`affected_area`, i.`summary`, i.`coordinator`,
            i.`updated_at`, p.`title` AS `plan_title`, p.`status` AS `plan_status`
     FROM `stavo_emergency_incidents` i
     LEFT JOIN `stavo_emergency_plans` p ON p.`id` = i.`plan_id` AND p.`school_region` = :region
     WHERE i.`status` != 'resolved'
     ORDER BY i.`updated_at` DESC
     LIMIT 50"
);
$incidentsStmt->execute([':region' => $schoolRegionCode]);
$incidents = $incidentsStmt->fetchAll();
$updatesByIncident = [];
if ($incidents !== []) {
    $ids = array_column($incidents, 'id');
    $placeholders = implode(', ', array_fill(0, count($ids), '?'));
    $updatesStmt = $db->prepare(
        "SELECT `incident_id`, `message`, `created_by`, `created_at`
         FROM `stavo_emergency_updates`
         WHERE `incident_id` IN (" . $placeholders . ")
         ORDER BY `created_at` DESC
         LIMIT 500"
    );
    $updatesStmt->execute($ids);
    foreach ($updatesStmt->fetchAll() as $update) {
        $id = (string) $update['incident_id'];
        if (count($updatesByIncident[$id] ?? []) < 3) {
            $updatesByIncident[$id][] = $update;
        }
    }
}
$statusLabels = ['prepared' => 'Vorbereitung', 'active' => 'Aktiv'];
$severityLabels = ['information' => 'Information', 'warning' => 'Erhöhte Aufmerksamkeit', 'critical' => 'Kritisch'];
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta http-equiv="refresh" content="60">
  <title>Mitarbeiter-Lagebild · STAVO</title>
  <link rel="stylesheet" href="assets/style.css">
  <link rel="stylesheet" href="assets/emergency.css">
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="teachers.php">STAVO · Mitarbeiter-Lagebild · v<?= emergencyDisplayEscape($savedAppVersion) ?></a>
    <nav aria-label="Mitarbeiter-Lagebild-Navigation">
      <ul class="nav-list">
        <li><a href="teachers.php">Lehrkräfte-Portal</a></li>
        <?php if (stavoHasPermission($db, $currentUser, 'system.manage')): ?><li><a href="emergency_admin.php">Lageverwaltung</a></li><?php endif; ?>
        <li><a href="<?= emergencyDisplayEscape($logoutUrl) ?>">Abmelden</a></li>
      </ul>
    </nav>
  </div>
</header>
<main class="container staff-emergency">
  <section class="hero"><div class="hero-card">
    <span class="hero-eyebrow">Nur für berechtigte Mitarbeitende</span>
    <h1>Mitarbeiter-Lagebild</h1>
    <p>Zeigt freigegebene Pläne für die konfigurierte Schulregion und die derzeit erfassten Lagen. Die offiziellen schulischen Alarm- und Notfallabläufe haben immer Vorrang.</p>
  </div></section>

  <section class="surface">
    <h2>Aktuelle Lagen</h2>
    <?php if ($incidents === []): ?>
      <p>Derzeit sind keine offenen Lagen eingetragen.</p>
    <?php else: ?>
      <div class="staff-emergency-list">
        <?php foreach ($incidents as $incident): ?>
          <?php $updates = $updatesByIncident[(string) $incident['id']] ?? []; ?>
          <article class="staff-emergency-card">
            <h3><?= emergencyDisplayEscape((string) $incident['title']) ?></h3>
            <div class="staff-emergency-meta">
              <?= emergencyDisplayEscape($statusLabels[(string) $incident['status']] ?? 'Status prüfen') ?> ·
              <?= emergencyDisplayEscape($severityLabels[(string) $incident['severity']] ?? 'Einstufung prüfen') ?> ·
              Aktualisiert <?= emergencyDisplayEscape((string) $incident['updated_at']) ?>
            </div>
            <?php if ((string) $incident['affected_area'] !== ''): ?><p>Bereich: <?= emergencyDisplayEscape((string) $incident['affected_area']) ?></p><?php endif; ?>
            <?php if ((string) $incident['coordinator'] !== ''): ?><p>Zuständigkeit: <?= emergencyDisplayEscape((string) $incident['coordinator']) ?></p><?php endif; ?>
            <p><?= nl2br(emergencyDisplayEscape((string) $incident['summary'])) ?></p>
            <?php if ((string) ($incident['plan_title'] ?? '') !== '' && (string) ($incident['plan_status'] ?? '') === 'approved'): ?>
              <p>Freigegebener Plan: <strong><?= emergencyDisplayEscape((string) $incident['plan_title']) ?></strong></p>
            <?php else: ?>
              <p class="staff-emergency-warning">Für diese Lage ist kein aktuell freigegebener Plan zugeordnet. Nutze die offiziellen Schulabläufe und informiere die zuständige Leitung.</p>
            <?php endif; ?>
            <?php if ($updates !== []): ?>
              <h4>Letzte Meldungen</h4>
              <ol class="staff-emergency-timeline">
                <?php foreach ($updates as $update): ?>
                  <li><time><?= emergencyDisplayEscape((string) $update['created_at']) ?> · <?= emergencyDisplayEscape((string) $update['created_by']) ?></time><?= nl2br(emergencyDisplayEscape((string) $update['message'])) ?></li>
                <?php endforeach; ?>
              </ol>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <section class="surface">
    <h2>Freigegebene Notfallpläne</h2>
    <?php if ($plans === []): ?>
      <p><?= $schoolRegionCode === '' ? 'Die Schulregion ist noch nicht konfiguriert.' : 'Für diese Schulregion sind noch keine Pläne freigegeben.' ?> Maßgeblich bleiben die offiziellen schulischen Unterlagen.</p>
    <?php else: ?>
      <div class="staff-emergency-list">
        <?php foreach ($plans as $plan): ?>
          <article class="staff-emergency-plan">
            <div class="staff-emergency-meta"><?= emergencyDisplayEscape((string) $plan['situation']) ?> · Quelle: <?= emergencyDisplayEscape((string) $plan['official_source']) ?> · Freigegeben von <?= emergencyDisplayEscape((string) $plan['approved_by']) ?> am <?= emergencyDisplayEscape((string) $plan['approved_at']) ?></div>
            <h3><?= emergencyDisplayEscape((string) $plan['title']) ?></h3>
            <h4>Geltungsbereich / Zweck</h4>
            <div class="staff-emergency-plan-body"><?= emergencyDisplayEscape((string) $plan['purpose']) ?></div>
            <h4>Freigegebener Ablauf</h4>
            <div class="staff-emergency-plan-body"><?= emergencyDisplayEscape((string) $plan['procedure_text']) ?></div>
            <?php if ((string) $plan['communication'] !== ''): ?>
              <h4>Interne Kommunikation / Kontaktwege</h4>
              <div class="staff-emergency-plan-body"><?= emergencyDisplayEscape((string) $plan['communication']) ?></div>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
