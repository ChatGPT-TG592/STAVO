<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();
$currentUser = strtolower(trim((string) ($_SESSION['mosaic_db_user'] ?? '')));

$isAuthorized = false;
if ($currentUser !== '') {
    $uStmt = $db->prepare("SELECT `active` FROM `mosaic_users` WHERE LOWER(`username`) = :u LIMIT 1");
    $uStmt->execute([':u' => $currentUser]);
    if ((int) $uStmt->fetchColumn() === 1) {
        $isAuthorized = true;
    }
}

$totalEvents = (int) $db->query("SELECT COUNT(*) FROM `mosaic_events`")->fetchColumn();
$totalClassbook = (int) $db->query("SELECT COUNT(*) FROM `mosaic_classbook_entries`")->fetchColumn();
$totalStudents = (int) $db->query("SELECT COUNT(*) FROM `mosaic_students` WHERE `active` = 1")->fetchColumn();
$totalTasks = (int) $db->query("SELECT COUNT(*) FROM `mosaic_tasks`")->fetchColumn();

$recentAudit = $isAuthorized
    ? $db->query("SELECT * FROM `mosaic_audit_logs` ORDER BY `created_at` DESC LIMIT 25")->fetchAll()
    : [];

$esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic Insights</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="index.php">
        <img src="assets/mosaic-badge.png" alt="Mosaic Logo">
        <div>
          <div class="brand-name">Mosaic Insights</div>
          <div class="brand-sub">Kennzahlen &amp; Aktivitäten</div>
        </div>
      </a>
      <nav class="nav-links">
        <a class="btn" href="index.php">Startseite</a>
        <a class="btn" href="mosaic_hub.php">Hub</a>
        <a class="btn btn-primary" href="admin.php">Verwaltung</a>
      </nav>
    </div>
  </header>

  <main class="container" style="padding-top:24px; padding-bottom:36px;">
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:14px; margin-bottom:20px;">
      <div class="surface">
        <div style="font-size:0.82rem; color:var(--mosaic-muted);">Termine gesamt</div>
        <div style="font-size:1.7rem; font-weight:700; color:var(--mosaic-plum);"><?= $totalEvents ?></div>
      </div>
      <div class="surface">
        <div style="font-size:0.82rem; color:var(--mosaic-muted);">Klassenbuch-Einträge</div>
        <div style="font-size:1.7rem; font-weight:700; color:var(--mosaic-plum);"><?= $totalClassbook ?></div>
      </div>
      <div class="surface">
        <div style="font-size:0.82rem; color:var(--mosaic-muted);">Aktive Schülerprofile</div>
        <div style="font-size:1.7rem; font-weight:700; color:var(--mosaic-plum);"><?= $totalStudents ?></div>
      </div>
      <div class="surface">
        <div style="font-size:0.82rem; color:var(--mosaic-muted);">Aufgaben gesamt</div>
        <div style="font-size:1.7rem; font-weight:700; color:var(--mosaic-plum);"><?= $totalTasks ?></div>
      </div>
    </div>

    <?php if ($isAuthorized): ?>
      <section class="surface">
        <h2 style="margin:0 0 12px; color:var(--mosaic-plum); font-size:1.15rem;">Letzte System- &amp; Team-Einträge</h2>
        <div style="overflow-x:auto;">
          <table class="data-table">
            <thead>
              <tr>
                <th>Zeit</th>
                <th>Nutzer</th>
                <th>Aktion</th>
                <th>Ziel</th>
                <th>Details</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($recentAudit as $row): ?>
                <tr>
                  <td><?= $esc((string) $row['created_at']) ?></td>
                  <td><?= $esc((string) $row['actor_user']) ?></td>
                  <td><?= $esc((string) $row['action_key']) ?></td>
                  <td><?= $esc((string) $row['target_type']) ?> <?= $esc((string) $row['target_id']) ?></td>
                  <td><?= $esc((string) $row['details']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php else: ?>
      <section class="surface">
        <p style="margin:0; color:var(--mosaic-muted);">Detaillierte Protokolle sind nach Anmeldung im <a href="mosaic_hub.php">Team-Hub</a> sichtbar.</p>
      </section>
    <?php endif; ?>
  </main>

  <?= mosaicRenderAutoSyncScript('api_sync.php', 15000, false) ?>
</body>
</html>