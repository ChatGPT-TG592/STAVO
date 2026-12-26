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
    'accent_primary' => '#6e1d36',
    'accent_secondary' => '#36163b',
]);

$displayConfig = mosaicGetMetaJson($db, 'display_config', [
    'layout' => 'split',
    'audience' => 'all',
    'auto_rotate' => true,
    'ticker_enabled' => true,
    'ticker_speed' => 24,
]);

$announcement = mosaicGetMetaJson($db, 'announcement', [
    'enabled' => false,
    'level' => 'info',
    'title' => '',
    'text' => '',
    'cta_label' => '',
    'cta_url' => '',
]);

$requestedAudience = strtolower(trim((string) ($_GET['audience'] ?? '')));
$allowedAudiences = ['all', 'students', 'parents', 'teachers'];
$activeAudience = in_array($requestedAudience, $allowedAudiences, true)
    ? $requestedAudience
    : (in_array((string) ($displayConfig['audience'] ?? 'all'), $allowedAudiences, true) ? (string) $displayConfig['audience'] : 'all');

$isTeamAuthenticated = false;
$loggedInUser = strtolower(trim((string) ($_SESSION['mosaic_db_user'] ?? '')));
if ($loggedInUser !== '') {
    $uStmt = $db->prepare("SELECT `active` FROM `mosaic_users` WHERE LOWER(`username`) = :u LIMIT 1");
    $uStmt->execute([':u' => $loggedInUser]);
    if ((int) $uStmt->fetchColumn() === 1) {
        $isTeamAuthenticated = true;
    }
}

$slidesRaw = $db->query("SELECT * FROM `mosaic_slides` WHERE `visible` = 1 ORDER BY `sort_order` ASC, `id` ASC")->fetchAll();
$slides = [];
foreach ($slidesRaw as $sl) {
    $aud = strtolower(trim((string) ($sl['audience'] ?? 'both')));
    if ($aud === 'teachers' && !$isTeamAuthenticated && $activeAudience !== 'teachers') {
        continue;
    }
    if ($activeAudience === 'students' && $aud === 'parents') {
        continue;
    }
    if ($activeAudience === 'parents' && $aud === 'students') {
        continue;
    }
    $slides[] = $sl;
}

if (empty($slides)) {
    $slides[] = [
        'id' => 'sld_fallback',
        'title' => (string) ($settings['site_title'] ?? 'Mosaic – Safe Space'),
        'badge' => 'Safe Space',
        'body' => 'Willkommen im Mosaic Safe Space an der Carl-Krämer-Realschule Hilchenbach.',
        'image_url' => 'assets/mosaic-banner.png',
        'duration_sec' => 12,
        'audience' => 'both',
    ];
}

$today = date('Y-m-d');
$evStmt = $db->prepare("SELECT * FROM `mosaic_events` WHERE `event_date` >= :d ORDER BY `event_date` ASC, `start_time` ASC LIMIT 6");
$evStmt->execute([':d' => $today]);
$upcomingEvents = $evStmt->fetchAll();

$dutyStmt = $db->prepare("SELECT * FROM `mosaic_break_duty` WHERE `duty_date` >= :d ORDER BY `duty_date` ASC, `break_slot` ASC LIMIT 8");
$dutyStmt->execute([':d' => $today]);
$breakDuties = $dutyStmt->fetchAll();

$layout = in_array((string) ($displayConfig['layout'] ?? 'split'), ['split', 'showcase', 'compact'], true)
    ? (string) $displayConfig['layout']
    : 'split';
$autoRotate = !empty($displayConfig['auto_rotate']) && count($slides) > 1;
$tickerEnabled = !empty($displayConfig['ticker_enabled']);
$tickerSpeed = max(10, min(90, (int) ($displayConfig['ticker_speed'] ?? 24)));

$esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Display · <?= $esc((string) ($settings['site_title'] ?? 'Mosaic')) ?></title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    :root {
      --mosaic-wine: <?= $esc((string) ($settings['accent_primary'] ?? '#6e1d36')) ?>;
      --mosaic-plum: <?= $esc((string) ($settings['accent_secondary'] ?? '#36163b')) ?>;
    }
    body.disp-body {
      background: radial-gradient(circle at top left, rgba(110, 29, 54, 0.14), transparent 48%),
                  radial-gradient(circle at bottom right, rgba(54, 22, 59, 0.14), transparent 52%),
                  var(--mosaic-bg);
      min-height: 100vh;
      display: flex;
      flex-direction: column;
    }
    .disp-top {
      display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center;
      gap: 12px; padding: 14px 22px; background: rgba(255,255,255,0.92);
      border-bottom: 1px solid var(--mosaic-line); backdrop-filter: blur(8px);
    }
    .disp-main {
      flex: 1; padding: 20px 22px; display: grid; gap: 20px;
      grid-template-columns: minmax(0, 1.65fr) minmax(300px, 1fr);
      align-items: start;
    }
    .disp-main.layout-showcase { grid-template-columns: minmax(0, 1fr); }
    .disp-main.layout-compact { grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); }
    @media (max-width: 920px) { .disp-main { grid-template-columns: 1fr; } }
    .slide-card {
      background: #fff; border: 1px solid var(--mosaic-line); border-radius: 22px;
      overflow: hidden; box-shadow: 0 12px 30px rgba(45, 18, 42, 0.08);
    }
    .slide-hero {
      width: 100%; max-height: 360px; object-fit: cover; display: block;
      background: linear-gradient(135deg, var(--mosaic-wine), var(--mosaic-plum));
    }
    .slide-body-wrap { padding: 22px 24px; }
    .slide-title { margin: 8px 0 10px; font-size: clamp(1.4rem, 2.6vw, 2.1rem); color: var(--mosaic-plum); line-height: 1.2; }
    .slide-text { margin: 0; font-size: 1.05rem; line-height: 1.6; color: var(--mosaic-ink); white-space: pre-line; }
    .slide-controls {
      display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center;
      gap: 10px; padding: 12px 24px; background: #faf6f8; border-top: 1px solid var(--mosaic-line);
    }
    .ticker-bar {
      background: var(--mosaic-plum); color: #fff; padding: 10px 20px;
      font-size: 0.92rem; display: flex; gap: 18px; align-items: center; overflow: hidden;
    }
    .ticker-track { display: inline-flex; gap: 36px; white-space: nowrap; animation: mosaicTicker linear infinite; }
    @keyframes mosaicTicker {
      0% { transform: translateX(0); }
      100% { transform: translateX(-50%); }
    }
  </style>
</head>
<body class="disp-body">
  <header class="disp-top">
    <div style="display:flex; align-items:center; gap:12px;">
      <img src="assets/mosaic-badge.png" alt="Mosaic Logo" style="width:42px; height:42px; border-radius:12px; object-fit:cover;">
      <div>
        <strong><?= $esc((string) ($settings['site_title'] ?? 'Mosaic – Safe Space')) ?></strong>
        <div style="font-size:0.84rem; color:var(--mosaic-muted);"><?= $esc((string) ($settings['school_line'] ?? '')) ?> · Zielgruppe: <?= $esc($activeAudience) ?></div>
      </div>
    </div>
    <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
      <span id="dispClock" class="badge" style="font-weight:700;"></span>
      <a class="btn" href="index.php">Startseite</a>
      <a class="btn" href="mosaic_hub.php">Hub</a>
      <a class="btn" href="admin.php">Admin</a>
    </div>
  </header>

  <?php if (!empty($announcement['enabled']) && trim((string) ($announcement['text'] ?? '')) !== ''): ?>
    <div style="padding:12px 22px; background:#fff4d6; border-bottom:1px solid #f0d58c; color:#4d3800;">
      <strong><?= $esc((string) ($announcement['title'] ?? 'Hinweis')) ?>:</strong>
      <?= $esc((string) ($announcement['text'] ?? '')) ?>
    </div>
  <?php endif; ?>

  <main class="disp-main layout-<?= $esc($layout) ?>">
    <section class="slide-card" aria-live="polite">
      <?php $firstSlide = $slides[0]; ?>
      <?php $firstImg = trim((string) ($firstSlide['image_url'] ?? '')); ?>
      <?php if ($firstImg !== ''): ?>
        <img id="slideImg" class="slide-hero" src="<?= $esc($firstImg) ?>" alt="<?= $esc((string) ($firstSlide['title'] ?? 'Folie')) ?>">
      <?php endif; ?>
      <div class="slide-body-wrap">
        <span id="slideBadge" class="tag"><?= $esc((string) ($firstSlide['badge'] ?? 'Info')) ?></span>
        <h1 id="slideTitle" class="slide-title"><?= $esc((string) ($firstSlide['title'] ?? '')) ?></h1>
        <p id="slideText" class="slide-text"><?= $esc((string) ($firstSlide['body'] ?? '')) ?></p>
      </div>
      <div class="slide-controls">
        <div style="display:flex; gap:8px; align-items:center;">
          <button id="prevSlideBtn" class="btn" type="button">Zurück</button>
          <button id="nextSlideBtn" class="btn" type="button">Weiter</button>
          <button id="toggleAutoBtn" class="btn" type="button"><?= $autoRotate ? 'Auto: An' : 'Auto: Aus' ?></button>
        </div>
        <span id="slideCounter" style="font-size:0.86rem; color:var(--mosaic-muted);">1 / <?= count($slides) ?></span>
      </div>
    </section>

    <aside style="display:grid; gap:18px;">
      <div class="surface">
        <h2 style="margin:0 0 10px; font-size:1.1rem; color:var(--mosaic-plum);">Nächste Termine</h2>
        <?php if (empty($upcomingEvents)): ?>
          <p style="margin:0; color:var(--mosaic-muted); font-size:0.9rem;">Aktuell sind keine kommenden Termine eingetragen.</p>
        <?php else: ?>
          <ul style="list-style:none; padding:0; margin:0; display:grid; gap:10px;">
            <?php foreach ($upcomingEvents as $ev): ?>
              <li style="padding:10px 12px; border:1px solid var(--mosaic-line); border-radius:12px; background:#fcf9fb;">
                <div style="font-weight:700; font-size:0.94rem;"><?= $esc((string) $ev['title']) ?></div>
                <div style="font-size:0.82rem; color:var(--mosaic-muted); margin-top:2px;">
                  <?= $esc((string) $ev['event_date']) ?>
                  <?php if ((string) ($ev['start_time'] ?? '') !== ''): ?> · <?= $esc((string) $ev['start_time']) ?><?php endif; ?>
                  <?php if ((string) ($ev['location'] ?? '') !== ''): ?> · <?= $esc((string) $ev['location']) ?><?php endif; ?>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>

      <?php if ($isTeamAuthenticated || $activeAudience === 'teachers'): ?>
        <div class="surface">
          <h2 style="margin:0 0 10px; font-size:1.1rem; color:var(--mosaic-plum);">Pausen- & Team-Übersicht</h2>
          <?php if (empty($breakDuties)): ?>
            <p style="margin:0; color:var(--mosaic-muted); font-size:0.9rem;">Keine aktuellen Pausenaufsichten hinterlegt.</p>
          <?php else: ?>
            <ul style="list-style:none; padding:0; margin:0; display:grid; gap:8px;">
              <?php foreach ($breakDuties as $bd): ?>
                <li style="padding:9px 12px; border:1px solid var(--mosaic-line); border-radius:10px; font-size:0.88rem;">
                  <strong><?= $esc((string) $bd['duty_date']) ?> · <?= $esc((string) $bd['break_slot']) ?></strong>:
                  <?= $esc((string) $bd['person_name']) ?> (<?= $esc((string) $bd['room_or_area']) ?>)
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </aside>
  </main>

  <?php if ($tickerEnabled): ?>
    <?php
    $tickerItems = [];
    foreach ($upcomingEvents as $ev) {
        $tickerItems[] = (string) $ev['event_date'] . ': ' . (string) $ev['title'];
    }
    if (empty($tickerItems)) {
        $tickerItems[] = (string) ($settings['site_title'] ?? 'Mosaic – Safe Space') . ' · ' . (string) ($settings['school_line'] ?? '');
    }
    $tickerJoined = implode('  •  ', $tickerItems);
    ?>
    <div class="ticker-bar" aria-label="Lauftext">
      <strong>INFO</strong>
      <div style="overflow:hidden; flex:1;">
        <div class="ticker-track" style="animation-duration: <?= $tickerSpeed ?>s;">
          <span><?= $esc($tickerJoined) ?></span>
          <span aria-hidden="true"><?= $esc($tickerJoined) ?></span>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <script>
  (function () {
    const slides = <?= json_encode(array_map(static function (array $s): array {
        return [
            'title' => (string) ($s['title'] ?? ''),
            'badge' => (string) ($s['badge'] ?? 'Info'),
            'body' => (string) ($s['body'] ?? ''),
            'image_url' => (string) ($s['image_url'] ?? ''),
            'duration_sec' => max(4, min(120, (int) ($s['duration_sec'] ?? 12))),
        ];
    }, $slides), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

    let idx = 0;
    let autoRotate = <?= $autoRotate ? 'true' : 'false' ?>;
    let timerId = null;

    const titleEl = document.getElementById('slideTitle');
    const badgeEl = document.getElementById('slideBadge');
    const textEl = document.getElementById('slideText');
    const imgEl = document.getElementById('slideImg');
    const counterEl = document.getElementById('slideCounter');
    const prevBtn = document.getElementById('prevSlideBtn');
    const nextBtn = document.getElementById('nextSlideBtn');
    const toggleBtn = document.getElementById('toggleAutoBtn');
    const clockEl = document.getElementById('dispClock');

    function updateClock() {
      if (!clockEl) return;
      const now = new Date();
      clockEl.textContent = now.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }

    function scheduleNext() {
      if (timerId !== null) {
        clearTimeout(timerId);
        timerId = null;
      }
      if (!autoRotate || slides.length <= 1) return;
      const durMs = (slides[idx]?.duration_sec || 12) * 1000;
      timerId = setTimeout(function () {
        renderSlide((idx + 1) % slides.length);
      }, durMs);
    }

    function renderSlide(nextIdx) {
      if (!slides.length) return;
      idx = ((nextIdx % slides.length) + slides.length) % slides.length;
      const cur = slides[idx];
      if (titleEl) titleEl.textContent = cur.title;
      if (badgeEl) badgeEl.textContent = cur.badge;
      if (textEl) textEl.textContent = cur.body;
      if (imgEl && cur.image_url) {
        imgEl.src = cur.image_url;
        imgEl.alt = cur.title;
      }
      if (counterEl) counterEl.textContent = (idx + 1) + ' / ' + slides.length;
      scheduleNext();
    }

    if (prevBtn) prevBtn.addEventListener('click', function () { renderSlide(idx - 1); });
    if (nextBtn) nextBtn.addEventListener('click', function () { renderSlide(idx + 1); });
    if (toggleBtn) {
      toggleBtn.addEventListener('click', function () {
        autoRotate = !autoRotate;
        toggleBtn.textContent = autoRotate ? 'Auto: An' : 'Auto: Aus';
        scheduleNext();
      });
    }

    updateClock();
    setInterval(updateClock, 1000);
    scheduleNext();
  })();
  </script>
  <?= mosaicRenderAutoSyncScript('api_sync.php', 15000, true) ?>
</body>
</html>