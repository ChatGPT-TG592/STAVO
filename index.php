<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();

$settings = mosaicGetMetaJson($db, 'settings', [
    'site_title' => 'Mosaic – Safe Space',
    'school_line' => 'Carl-Krämer-Realschule Hilchenbach',
    'hero_eyebrow' => 'Safe Space · Schule · Gemeinschaft',
    'hero_title' => 'Ein geschützter Raum für dich im Schulalltag',
    'hero_lead' => 'Im Mosaic findest du Ruhe, offene Ohren, vertraulichen Austausch und gemeinsame Aktionen – respektvoll und ohne Druck.',
    'accent_primary' => '#6e1d36',
    'accent_secondary' => '#36163b',
    'legal_note' => 'Impressum & Datenschutz – Schulprojekt Mosaic (Carl-Krämer-Realschule Hilchenbach).',
]);

$announcement = mosaicGetMetaJson($db, 'announcement', [
    'enabled' => false,
    'level' => 'info',
    'title' => '',
    'text' => '',
    'cta_label' => '',
    'cta_url' => '',
]);

$blocks = $db->query("SELECT * FROM `mosaic_blocks` WHERE `visible` = 1 ORDER BY `sort_order` ASC, `id` ASC")->fetchAll();

$monthParam = trim((string) ($_GET['month'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthParam)) {
    $monthParam = date('Y-m');
}
[$calYear, $calMonth] = array_map('intval', explode('-', $monthParam));

$firstDayTs = mktime(0, 0, 0, $calMonth, 1, $calYear);
$daysInMonth = (int) date('t', $firstDayTs);
$startWeekday = (int) date('N', $firstDayTs); // 1 = Montag, 7 = Sonntag
$prevMonthTs = strtotime('-1 month', $firstDayTs);
$nextMonthTs = strtotime('+1 month', $firstDayTs);

$monthStartDate = sprintf('%04d-%02d-01', $calYear, $calMonth);
$monthEndDate = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $daysInMonth);

$evMonthStmt = $db->prepare(
    "SELECT * FROM `mosaic_events`
     WHERE `event_date` BETWEEN :s AND :e
     ORDER BY `event_date` ASC, `start_time` ASC"
);
$evMonthStmt->execute([':s' => $monthStartDate, ':e' => $monthEndDate]);
$monthEvents = $evMonthStmt->fetchAll();

$eventsByDay = [];
foreach ($monthEvents as $ev) {
    $dDay = (int) substr((string) $ev['event_date'], 8, 2);
    $eventsByDay[$dDay][] = $ev;
}

$selectedDateParam = trim((string) ($_GET['date'] ?? ''));
$selectedDate = mosaicIsValidIsoDate($selectedDateParam) ? $selectedDateParam : '';

$esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $esc((string) ($settings['site_title'] ?? 'Mosaic – Safe Space')) ?></title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    :root {
      --mosaic-wine: <?= $esc((string) ($settings['accent_primary'] ?? '#6e1d36')) ?>;
      --mosaic-plum: <?= $esc((string) ($settings['accent_secondary'] ?? '#36163b')) ?>;
    }
    .hero-box {
      background: linear-gradient(135deg, var(--mosaic-wine), var(--mosaic-plum));
      color: #fff; border-radius: 24px; padding: 28px 26px;
      box-shadow: 0 14px 34px rgba(54, 22, 59, 0.16);
    }
    .hero-box .tag { background: rgba(255,255,255,0.16); color: #fff; }
    .cal-grid {
      display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 6px; margin-top: 12px;
    }
    .cal-head {
      text-align: center; font-weight: 700; font-size: 0.78rem;
      color: var(--mosaic-muted); padding: 4px 0;
    }
    .cal-cell {
      min-height: 76px; border: 1px solid var(--mosaic-line); border-radius: 12px;
      padding: 6px; background: #fff; display: flex; flex-direction: column; gap: 4px;
    }
    .cal-cell.is-empty { background: #faf7f9; border-style: dashed; }
    .cal-cell.is-today { border-color: var(--mosaic-wine); box-shadow: inset 0 0 0 1px var(--mosaic-wine); }
    .cal-day-num { font-size: 0.82rem; font-weight: 700; color: var(--mosaic-plum); }
    .cal-ev-chip {
      font-size: 0.72rem; line-height: 1.25; padding: 3px 6px; border-radius: 6px;
      background: rgba(110, 29, 54, 0.1); color: var(--mosaic-wine); font-weight: 600;
      text-decoration: none; display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    }
    .cards-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px; margin-top: 12px; }
    .mini-card { border: 1px solid var(--mosaic-line); border-radius: 14px; padding: 14px; background: #fcf9fb; }
  </style>
</head>
<body>
  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="index.php">
        <img src="assets/mosaic-badge.png" alt="Mosaic Logo">
        <div>
          <div class="brand-name"><?= $esc((string) ($settings['site_title'] ?? 'Mosaic – Safe Space')) ?></div>
          <div class="brand-sub"><?= $esc((string) ($settings['school_line'] ?? '')) ?></div>
        </div>
      </a>
      <nav class="nav-links" aria-label="Hauptnavigation">
        <a class="btn" href="display.php">Display</a>
        <a class="btn" href="mosaic_hub.php">Team &amp; Portal</a>
        <a class="btn btn-primary" href="admin.php">Verwaltung</a>
      </nav>
    </div>
  </header>

  <main class="container" style="display:grid; gap:22px; padding-top:24px; padding-bottom:36px;">
    <?php if (!empty($announcement['enabled']) && trim((string) ($announcement['text'] ?? '')) !== ''): ?>
      <div class="surface" style="background:#fff4d6; border-color:#f0d58c; color:#4d3800;">
        <strong><?= $esc((string) ($announcement['title'] ?? 'Aktuelle Mitteilung')) ?>:</strong>
        <?= $esc((string) ($announcement['text'] ?? '')) ?>
        <?php if (!empty($announcement['cta_label']) && !empty($announcement['cta_url'])): ?>
          <a class="btn" style="margin-left:10px;" href="<?= $esc((string) $announcement['cta_url']) ?>"><?= $esc((string) $announcement['cta_label']) ?></a>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <section class="hero-box">
      <span class="tag"><?= $esc((string) ($settings['hero_eyebrow'] ?? 'Safe Space')) ?></span>
      <h1 style="margin:12px 0 10px; font-size:clamp(1.6rem, 3.2vw, 2.4rem); line-height:1.18;">
        <?= $esc((string) ($settings['hero_title'] ?? '')) ?>
      </h1>
      <p style="margin:0; max-width:68ch; font-size:1rem; line-height:1.6; opacity:0.95;">
        <?= $esc((string) ($settings['hero_lead'] ?? '')) ?>
      </p>
    </section>

    <div style="display:grid; grid-template-columns:minmax(0, 1.35fr) minmax(300px, 1fr); gap:22px; align-items:start;">
      <section class="surface" aria-label="Kalender">
        <div style="display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:10px;">
          <div>
            <span class="tag">Monatskalender</span>
            <h2 style="margin:6px 0 0; color:var(--mosaic-plum); font-size:1.3rem;">
              <?= $esc(mosaicFormatMonthYear($firstDayTs)) ?>
            </h2>
          </div>
          <div style="display:flex; gap:8px;">
            <a class="btn" href="?month=<?= $esc(date('Y-m', $prevMonthTs)) ?>">Vorheriger</a>
            <a class="btn" href="?month=<?= $esc(date('Y-m')) ?>">Heute</a>
            <a class="btn" href="?month=<?= $esc(date('Y-m', $nextMonthTs)) ?>">Nächster</a>
          </div>
        </div>

        <div class="cal-grid">
          <?php foreach (['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'] as $wd): ?>
            <div class="cal-head"><?= $esc($wd) ?></div>
          <?php endforeach; ?>

          <?php for ($i = 1; $i < $startWeekday; $i++): ?>
            <div class="cal-cell is-empty"></div>
          <?php endfor; ?>

          <?php $todayIso = date('Y-m-d'); ?>
          <?php for ($day = 1; $day <= $daysInMonth; $day++): ?>
            <?php
            $cellIso = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $day);
            $isToday = ($cellIso === $todayIso);
            $dayEvs = $eventsByDay[$day] ?? [];
            ?>
            <div class="cal-cell <?= $isToday ? 'is-today' : '' ?>">
              <div class="cal-day-num"><?= $day ?></div>
              <?php foreach ($dayEvs as $ev): ?>
                <a class="cal-ev-chip" href="?month=<?= $esc($monthParam) ?>&amp;date=<?= $esc($cellIso) ?>#termin-details">
                  <?= $esc((string) $ev['title']) ?>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endfor; ?>
        </div>

        <div id="termin-details" style="margin-top:18px; border-top:1px solid var(--mosaic-line); padding-top:14px;">
          <h3 style="margin:0 0 10px; font-size:1rem; color:var(--mosaic-plum);">
            <?php if ($selectedDate !== ''): ?>
              Termine am <?= $esc($selectedDate) ?>
            <?php else: ?>
              Termine im <?= $esc(mosaicFormatMonthYear($firstDayTs)) ?>
            <?php endif; ?>
          </h3>
          <?php
          $listEvents = $selectedDate !== ''
              ? array_values(array_filter($monthEvents, static fn(array $e): bool => (string) $e['event_date'] === $selectedDate))
              : $monthEvents;
          ?>
          <?php if (empty($listEvents)): ?>
            <p style="margin:0; color:var(--mosaic-muted); font-size:0.9rem;">Für diesen Zeitraum sind keine Termine eingetragen.</p>
          <?php else: ?>
            <div style="display:grid; gap:10px;">
              <?php foreach ($listEvents as $ev): ?>
                <article style="border:1px solid var(--mosaic-line); border-radius:12px; padding:12px 14px; background:#fcf9fb;">
                  <div style="display:flex; flex-wrap:wrap; justify-content:space-between; gap:8px;">
                    <strong><?= $esc((string) $ev['title']) ?></strong>
                    <span class="badge"><?= $esc((string) $ev['category']) ?></span>
                  </div>
                  <div style="font-size:0.84rem; color:var(--mosaic-muted); margin-top:4px;">
                    Datum: <?= $esc((string) $ev['event_date']) ?>
                    <?php if ((string) ($ev['start_time'] ?? '') !== ''): ?> · <?= $esc((string) $ev['start_time']) ?><?php endif; ?>
                    <?php if ((string) ($ev['end_time'] ?? '') !== ''): ?>–<?= $esc((string) $ev['end_time']) ?><?php endif; ?>
                    <?php if ((string) ($ev['location'] ?? '') !== ''): ?> · Ort: <?= $esc((string) $ev['location']) ?><?php endif; ?>
                  </div>
                  <?php if (trim((string) ($ev['description'] ?? '')) !== ''): ?>
                    <p style="margin:8px 0 0; font-size:0.92rem; line-height:1.5;"><?= nl2br($esc((string) $ev['description'])) ?></p>
                  <?php endif; ?>
                </article>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </section>

      <aside style="display:grid; gap:18px;">
        <?php foreach ($blocks as $blk): ?>
          <section class="surface">
            <h2 style="margin:0; font-size:1.15rem; color:var(--mosaic-plum);"><?= $esc((string) $blk['title']) ?></h2>
            <?php if (trim((string) ($blk['subtitle'] ?? '')) !== ''): ?>
              <p style="margin:4px 0 10px; font-size:0.88rem; color:var(--mosaic-muted);"><?= $esc((string) $blk['subtitle']) ?></p>
            <?php endif; ?>

            <?php if (($blk['block_type'] ?? 'text') === 'cards'): ?>
              <?php $cards = json_decode((string) ($blk['items_json'] ?? '[]'), true); ?>
              <?php if (is_array($cards) && !empty($cards)): ?>
                <div class="cards-grid">
                  <?php foreach ($cards as $c): ?>
                    <?php if (!is_array($c)) continue; ?>
                    <div class="mini-card">
                      <?php if (!empty($c['meta'])): ?>
                        <span class="tag"><?= $esc((string) $c['meta']) ?></span>
                      <?php endif; ?>
                      <h3 style="margin:8px 0 6px; font-size:1rem;"><?= $esc((string) ($c['title'] ?? '')) ?></h3>
                      <p style="margin:0; font-size:0.88rem; line-height:1.45; color:var(--mosaic-muted);"><?= $esc((string) ($c['text'] ?? '')) ?></p>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            <?php else: ?>
              <?php if (trim((string) ($blk['body'] ?? '')) !== ''): ?>
                <p style="margin:8px 0 0; font-size:0.94rem; line-height:1.6;"><?= nl2br($esc((string) $blk['body'])) ?></p>
              <?php endif; ?>
            <?php endif; ?>
          </section>
        <?php endforeach; ?>
      </aside>
    </div>
  </main>

  <footer class="site-footer">
    <div class="container" style="display:flex; flex-wrap:wrap; justify-content:space-between; gap:12px; font-size:0.86rem; color:var(--mosaic-muted);">
      <span><?= $esc((string) ($settings['legal_note'] ?? '')) ?></span>
      <span>Mosaic v<?= $esc(MOSAIC_APP_VERSION) ?></span>
    </div>
  </footer>

  <?= mosaicRenderAutoSyncScript('api_sync.php', 15000, true) ?>
</body>
</html>