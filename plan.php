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
  <title>Stunden- &amp; Vertretungsplan (v<?= planEscape($savedAppVersion) ?>)</title>
  <meta name="description" content="Öffentlicher Stunden- und Vertretungsplan der Schule.">
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .public-plan { overflow-x:auto; }
    .public-plan table { width:100%; min-width:720px; border-collapse:collapse; }
    .public-plan th,.public-plan td { border:1px solid var(--mosaic-line); padding:10px; text-align:left; vertical-align:top; }
    .public-plan th { background:#f6effa; color:var(--mosaic-plum); }
    .public-plan .selected-day { background:#fff7e6; }
    .public-plan-time { display:block; color:var(--mosaic-muted); font-size:.82rem; white-space:nowrap; }
    .public-plan-change { display:inline-block; margin-bottom:4px; padding:2px 7px; border-radius:999px; background:#fff0f3; color:#7d152b; font-size:.76rem; font-weight:800; }
    .public-plan-empty { color:var(--mosaic-muted); }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php">Mosaic · Stunden- &amp; Vertretungsplan · v<?= planEscape($savedAppVersion) ?></a>
    <nav aria-label="Plan-Navigation">
      <ul class="nav-list">
        <li><a href="index.php">Startseite</a></li>
        <li><a href="admin.php">Team-Studio</a></li>
      </ul>
    </nav>
  </div>
</header>
<main class="container" style="padding-top:24px; padding-bottom:64px;">
  <section class="hero">
    <h1>Stunden- &amp; Vertretungsplan</h1>
    <p>Die Vertretungsübersicht zeigt alle Klassen für das ausgewählte Datum. Darunter kannst du zusätzlich den Wochenplan einer Klasse ansehen.</p>
  </section>

  <section class="surface" style="margin-bottom:18px;">
    <form method="get" class="grid-2">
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

  <section class="surface" style="margin-bottom:18px;">
    <h2>Alle Vertretungen · <?= planEscape($dateLabel) ?></h2>
    <?php if ($allSubstitutions === []): ?>
      <p class="public-plan-empty">Für dieses Datum sind keine Vertretungen oder Änderungen eingetragen.</p>
    <?php else: ?>
      <div class="public-plan">
        <table>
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
      <h2><?= planEscape($className) ?> · Wochenübersicht</h2>
      <div class="public-plan">
        <table>
          <thead>
            <tr>
              <th>Stunde</th>
              <?php foreach ($weekdays as $weekday => $name):
                  $columnDate = $monday->modify('+' . ($weekday - 1) . ' days');
              ?>
                <th class="<?= $weekday === $selectedWeekday ? 'selected-day' : '' ?>">
                  <?= planEscape($name) ?>
                  <span class="public-plan-time"><?= planEscape($columnDate->format('d.m.')) ?></span>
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
              <th><?= $period ?>. Stunde<?= $timeLabel !== '' ? '<span class="public-plan-time">' . planEscape($timeLabel) . '</span>' : '' ?></th>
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
                    <span class="public-plan-change">ENTFÄLLT<?= (int) $change['period_count'] === 2 ? ' · Doppelstunde ' . ((int) $change['period_offset'] + 1) . '/2' : '' ?></span>
                    <?php if ((string) $change['notes'] !== ''): ?><div><?= planEscape((string) $change['notes']) ?></div><?php endif; ?>
                  <?php elseif ($change !== null): ?>
                    <span class="public-plan-change">ÄNDERUNG<?= (int) $change['period_count'] === 2 ? ' · Doppelstunde ' . ((int) $change['period_offset'] + 1) . '/2' : '' ?></span>
                    <strong><?= planEscape($changeSubject) ?></strong>
                    <?php if ($teacher !== ''): ?><div><?= planEscape($teacher) ?></div><?php endif; ?>
                    <?php if ($room !== ''): ?><div>Raum <?= planEscape($room) ?></div><?php endif; ?>
                    <?php if ((string) $change['notes'] !== ''): ?><div><?= planEscape((string) $change['notes']) ?></div><?php endif; ?>
                  <?php elseif ($entry !== null): ?>
                    <strong><?= planEscape((string) $entry['subject']) ?></strong>
                    <?php if ((int) $entry['period_count'] === 2): ?><span class="public-plan-time">Doppelstunde <?= (int) $entry['period_offset'] + 1 ?>/2</span><?php endif; ?>
                    <?php if ((string) $entry['teacher'] !== ''): ?><div><?= planEscape((string) $entry['teacher']) ?></div><?php endif; ?>
                    <?php if ((string) $entry['room'] !== ''): ?><div>Raum <?= planEscape((string) $entry['room']) ?></div><?php endif; ?>
                  <?php else: ?>
                    <span class="public-plan-empty">–</span>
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
  <p style="margin-top:14px; color:var(--mosaic-muted); font-size:.85rem;">Öffentliche Anzeige. Bitte keine personenbezogenen oder vertraulichen Angaben in Vertretungshinweisen eintragen.</p>
</main>
<?= mosaicRenderAutoSyncScript('api_sync.php', 60000, true) ?>
</body>
</html>
