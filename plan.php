<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicSendSecurityHeaders();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();
$savedAppVersion = mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);
$date = is_string($_GET['date'] ?? null) ? $_GET['date'] : date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $date = date('Y-m-d');
}
[$year, $month, $day] = array_map('intval', explode('-', $date));
if (!checkdate($month, $day, $year)) {
    $date = date('Y-m-d');
}

$classes = $db->query(
    "SELECT `class_name` FROM `mosaic_classes`
     UNION SELECT DISTINCT `class_name` FROM `mosaic_timetable_entries`
     UNION SELECT DISTINCT `class_name` FROM `mosaic_substitutions`
     ORDER BY `class_name`"
)->fetchAll(PDO::FETCH_COLUMN);
$className = is_string($_GET['class'] ?? null) ? trim($_GET['class']) : '';
if (!in_array($className, $classes, true)) {
    $className = (string) ($classes[0] ?? '');
}

$periodTimes = [];
foreach ($db->query("SELECT `period_number`, `start_time`, `end_time` FROM `mosaic_period_times` WHERE `period_number` BETWEEN 1 AND 9")->fetchAll() as $row) {
    $periodTimes[(int) $row['period_number']] = $row;
}

$schedule = [];
$substitutions = [];
$allSubstitutions = [];
if ($className !== '') {
    $stmt = $db->prepare(
        "SELECT `weekday`, `period_number`, `period_count`, `subject`, `teacher`, `room`
         FROM `mosaic_timetable_entries`
         WHERE `class_name` = :class_name
         ORDER BY `weekday`, `period_number`"
    );
    $stmt->execute([':class_name' => $className]);
    foreach ($stmt->fetchAll() as $row) {
        $count = max(1, min(2, (int) $row['period_count']));
        for ($offset = 0; $offset < $count; $offset++) {
            $period = (int) $row['period_number'] + $offset;
            $schedule[(int) $row['weekday']][$period] = array_merge($row, ['period_offset' => $offset]);
        }
    }
}

 $stmt = $db->prepare(
    "SELECT `class_name`, `period_number`, `period_count`, `status`, `subject`, `teacher`, `room`, `notes`
     FROM `mosaic_substitutions`
     WHERE `substitute_date` = :date
     ORDER BY `class_name`, `period_number`"
);
$stmt->execute([':date' => $date]);
$allSubstitutions = $stmt->fetchAll();
foreach ($allSubstitutions as $row) {
    if ((string) $row['class_name'] === $className) {
        $count = max(1, min(2, (int) $row['period_count']));
        for ($offset = 0; $offset < $count; $offset++) {
            $period = (int) $row['period_number'] + $offset;
            $substitutions[$period] = array_merge($row, ['period_offset' => $offset]);
        }
    }
}

$weekdays = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag'];
$selectedWeekday = (int) date('N', strtotime($date));
$dateLabel = $weekdays[$selectedWeekday] ?? '';
$dateLabel .= ' ' . date('d.m.Y', strtotime($date));
$dateObject = new DateTimeImmutable($date);
$monday = $dateObject->modify('-' . ($selectedWeekday - 1) . ' days');
function planEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Stave · Stunden- &amp; Vertretungsplan (v<?= planEscape($savedAppVersion) ?>)</title>
  <meta name="description" content="Öffentlicher Stunden- und Vertretungsplan der Schule.">
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .plan-page { display:grid; gap:18px; padding-top:24px; padding-bottom:64px; }
    .plan-hero { padding:0; }
    .plan-hero .hero-card { margin:0; }
    .plan-filter { display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); align-items:end; gap:14px; }
    .plan-filter .field { margin:0; }
    .plan-filter .btn { margin-bottom:0; }
    .plan-section-heading { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap; margin:0 0 14px; }
    .plan-section-heading h2 { margin:0; color:var(--mosaic-plum); font-size:1.2rem; }
    .plan-section-heading p { margin:4px 0 0; color:var(--mosaic-muted); font-size:.9rem; }
    .plan-table-wrap { overflow-x:auto; border:1px solid var(--mosaic-line); border-radius:12px; }
    .plan-table { width:100%; min-width:720px; border-collapse:collapse; }
    .plan-table th,.plan-table td { border-bottom:1px solid var(--mosaic-line); padding:11px 12px; text-align:left; vertical-align:top; }
    .plan-table thead th { background:#f6effa; color:var(--mosaic-plum); font-size:.85rem; }
    .plan-table tbody tr:last-child > * { border-bottom:0; }
    .plan-table tbody tr:nth-child(even) { background:#fcfafc; }
    .plan-table .selected-day { background:#fff7e6; }
    .plan-table-time { display:block; margin-top:3px; color:var(--mosaic-muted); font-size:.82rem; white-space:nowrap; }
    .plan-change-badge { display:inline-block; margin-bottom:5px; padding:3px 8px; border:1px solid #f3b6c2; border-radius:999px; background:#fff0f3; color:#7d152b; font-size:.72rem; font-weight:800; letter-spacing:.03em; }
    .plan-empty-state { margin:0; padding:14px 16px; border-radius:12px; background:#f8f3f8; color:var(--mosaic-muted); }
    .plan-disclaimer { margin:0; color:var(--mosaic-muted); font-size:.84rem; }
    @media (max-width:639px) {
      .plan-table th,.plan-table td { padding:9px; }
      .plan-section-heading h2 { font-size:1.08rem; }
    }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">Stave · Stunden- &amp; Vertretungsplan · v<?= planEscape($savedAppVersion) ?></a>
    <nav aria-label="Plan-Navigation">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="admin.php">Team-Studio</a></li>
      </ul>
    </nav>
  </div>
</header>
<main class="container plan-page">
  <section class="hero plan-hero">
    <div class="hero-card">
      <span class="hero-eyebrow">Öffentlicher Schulplan</span>
      <h1>Stunden- &amp; Vertretungsplan</h1>
      <p>Alle Vertretungen für den gewählten Tag und der Wochenplan der ausgewählten Klasse auf einen Blick.</p>
    </div>
  </section>

  <section class="surface">
    <form method="get" class="plan-filter">
      <div class="field">
        <label for="class">Klasse</label>
        <select id="class" name="class" required>
          <?php foreach ($classes as $class): ?>
            <option value="<?= planEscape((string) $class) ?>" <?= $className === $class ? 'selected' : '' ?>><?= planEscape((string) $class) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="date">Vertretungen für Datum</label>
        <input id="date" name="date" type="date" value="<?= planEscape($date) ?>" required>
      </div>
      <div><button class="btn" type="submit">Plan anzeigen</button></div>
    </form>
  </section>

  <section class="surface">
    <div class="plan-section-heading">
      <div>
        <h2>Alle Vertretungen</h2>
        <p><?= planEscape($dateLabel) ?> · alle Klassen</p>
      </div>
      <span class="tag"><?= count($allSubstitutions) ?> <?= count($allSubstitutions) === 1 ? 'Änderung' : 'Änderungen' ?></span>
    </div>
    <?php if ($allSubstitutions === []): ?>
      <p class="plan-empty-state">Für dieses Datum sind keine Vertretungen oder Änderungen eingetragen.</p>
    <?php else: ?>
      <div class="plan-table-wrap">
        <table class="plan-table">
          <thead><tr><th>Klasse</th><th>Stunde</th><th>Status</th><th>Fach</th><th>Lehrkraft</th><th>Raum</th><th>Hinweis</th></tr></thead>
          <tbody>
          <?php foreach ($allSubstitutions as $substitution):
              $subPeriod = (int) $substitution['period_number'];
              $subLastPeriod = $subPeriod + (int) $substitution['period_count'] - 1;
              $subPeriodLabel = $subLastPeriod > $subPeriod
                  ? $subPeriod . '.–' . $subLastPeriod . '. Stunde'
                  : $subPeriod . '. Stunde';
          ?>
            <tr>
              <td><strong><?= planEscape((string) $substitution['class_name']) ?></strong></td>
              <td><?= planEscape($subPeriodLabel) ?></td>
              <td><?= $substitution['status'] === 'cancelled' ? 'Entfällt' : 'Geändert / vertreten' ?></td>
              <td><?= planEscape((string) $substitution['subject']) ?></td>
              <td><?= planEscape((string) $substitution['teacher']) ?></td>
              <td><?= planEscape((string) $substitution['room']) ?></td>
              <td><?= planEscape((string) $substitution['notes']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <?php if ($className === ''): ?>
    <div class="notice">Derzeit sind noch keine Klassen oder Stundenplaneinträge vorhanden.</div>
  <?php else: ?>
    <section class="surface">
      <div class="plan-section-heading">
        <div>
          <h2><?= planEscape($className) ?> · Wochenübersicht</h2>
          <p>Die markierte Spalte entspricht dem gewählten Datum.</p>
        </div>
      </div>
      <div class="plan-table-wrap">
        <table class="plan-table">
          <thead>
            <tr>
              <th>Stunde</th>
              <?php foreach ($weekdays as $weekday => $name):
                  $columnDate = $monday->modify('+' . ($weekday - 1) . ' days');
              ?>
                <th class="<?= $weekday === $selectedWeekday ? 'selected-day' : '' ?>">
                  <?= planEscape($name) ?>
                  <span class="plan-table-time"><?= planEscape($columnDate->format('d.m.')) ?></span>
                </th>
              <?php endforeach; ?>
            </tr>
          </thead>
          <tbody>
          <?php for ($period = 1; $period <= 9; $period++):
              $times = $periodTimes[$period] ?? ['start_time' => '', 'end_time' => ''];
              $timeLabel = trim((string) $times['start_time']) !== '' && trim((string) $times['end_time']) !== ''
                  ? trim((string) $times['start_time']) . '–' . trim((string) $times['end_time'])
                  : '';
          ?>
            <tr>
              <th><?= $period ?>. Stunde<?= $timeLabel !== '' ? '<span class="plan-table-time">' . planEscape($timeLabel) . '</span>' : '' ?></th>
              <?php foreach ($weekdays as $weekday => $name):
                  $entry = $schedule[$weekday][$period] ?? null;
                  $change = $weekday === $selectedWeekday ? ($substitutions[$period] ?? null) : null;
                  $changeSubject = $change !== null ? (string) $change['subject'] : '';
                  if ($changeSubject === '' && $entry !== null) {
                      $changeSubject = (string) $entry['subject'];
                  }
                  if ($changeSubject === '') {
                      $changeSubject = 'Stundenänderung';
                  }
                  $teacher = $change !== null && $change['teacher'] !== ''
                      ? (string) $change['teacher']
                      : (string) ($entry['teacher'] ?? '');
                  $room = $change !== null && $change['room'] !== ''
                      ? (string) $change['room']
                      : (string) ($entry['room'] ?? '');
              ?>
                <td class="<?= $weekday === $selectedWeekday ? 'selected-day' : '' ?>">
                  <?php if ($change !== null && $change['status'] === 'cancelled'): ?>
                    <span class="plan-change-badge">ENTFÄLLT<?= (int) $change['period_count'] === 2 ? ' · Doppelstunde ' . ((int) $change['period_offset'] + 1) . '/2' : '' ?></span>
                    <?php if ((string) $change['notes'] !== ''): ?><div><?= planEscape((string) $change['notes']) ?></div><?php endif; ?>
                  <?php elseif ($change !== null): ?>
                    <span class="plan-change-badge">ÄNDERUNG<?= (int) $change['period_count'] === 2 ? ' · Doppelstunde ' . ((int) $change['period_offset'] + 1) . '/2' : '' ?></span>
                    <strong><?= planEscape($changeSubject) ?></strong>
                    <?php if ($teacher !== ''): ?><div><?= planEscape($teacher) ?></div><?php endif; ?>
                    <?php if ($room !== ''): ?><div>Raum <?= planEscape($room) ?></div><?php endif; ?>
                    <?php if ((string) $change['notes'] !== ''): ?><div><?= planEscape((string) $change['notes']) ?></div><?php endif; ?>
                  <?php elseif ($entry !== null): ?>
                    <strong><?= planEscape((string) $entry['subject']) ?></strong>
                    <?php if ((int) $entry['period_count'] === 2): ?><span class="plan-table-time">Doppelstunde <?= (int) $entry['period_offset'] + 1 ?>/2</span><?php endif; ?>
                    <?php if ((string) $entry['teacher'] !== ''): ?><div><?= planEscape((string) $entry['teacher']) ?></div><?php endif; ?>
                    <?php if ((string) $entry['room'] !== ''): ?><div>Raum <?= planEscape((string) $entry['room']) ?></div><?php endif; ?>
                  <?php else: ?>
                    <span class="plan-empty-state">–</span>
                  <?php endif; ?>
                </td>
              <?php endforeach; ?>
            </tr>
          <?php endfor; ?>
          </tbody>
        </table>
      </div>
    </section>
  <?php endif; ?>
  <p class="plan-disclaimer">Öffentliche Anzeige. Bitte keine personenbezogenen oder vertraulichen Angaben in Vertretungshinweisen eintragen.</p>
</main>
<?= mosaicRenderAutoSyncScript('api_sync.php', 60000, true) ?>
</body>
</html>
