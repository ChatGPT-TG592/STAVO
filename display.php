<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();
mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);

function dh(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function getDisplayMeta(PDO $db, string $key, array $default = []): array
{
    $stmt = $db->prepare("SELECT `meta_value` FROM `mosaic_meta` WHERE `meta_key` = :k LIMIT 1");
    $stmt->execute([':k' => $key]);
    $row = $stmt->fetch();
    if (!$row) {
        return $default;
    }
    $decoded = json_decode((string) $row['meta_value'], true);
    return is_array($decoded) ? array_merge($default, $decoded) : $default;
}

function getDisplayActiveAnnouncements(PDO $db): array
{
    $rawMulti = getDisplayMeta($db, 'announcements', []);
    $items = isset($rawMulti['items']) && is_array($rawMulti['items'])
        ? $rawMulti['items']
        : (array_is_list($rawMulti) ? $rawMulti : []);

    $active = [];
    foreach ($items as $row) {
        if (!is_array($row) || empty($row['enabled'])) {
            continue;
        }
        $title = trim((string) ($row['title'] ?? ''));
        $text = trim((string) ($row['text'] ?? ''));
        if ($title === '' && $text === '') {
            continue;
        }
        $active[] = [
            'level' => in_array((string) ($row['level'] ?? 'info'), ['info', 'warning', 'urgent'], true)
                ? (string) $row['level'] : 'info',
            'title' => $title,
            'text' => $text,
        ];
    }

    if (empty($active)) {
        $legacy = getDisplayMeta($db, 'announcement', []);
        if (!empty($legacy['enabled'])) {
            $title = trim((string) ($legacy['title'] ?? ''));
            $text = trim((string) ($legacy['text'] ?? ''));
            if ($title !== '' || $text !== '') {
                $active[] = [
                    'level' => in_array((string) ($legacy['level'] ?? 'info'), ['info', 'warning', 'urgent'], true)
                        ? (string) $legacy['level'] : 'info',
                    'title' => $title,
                    'text' => $text,
                ];
            }
        }
    }

    return $active;
}

function buildDisplayTickerString(array $announcements): string
{
    $parts = [];
    foreach ($announcements as $a) {
        $t = trim((string) ($a['title'] ?? ''));
        $b = preg_replace('/\s+/', ' ', trim((string) ($a['text'] ?? '')));
        $line = ($t !== '' ? $t . ': ' : '') . $b;
        if ($line !== '') {
            $parts[] = $line;
        }
    }
    return implode('   ///   ', $parts);
}

$displayConfig = getDisplayMeta($db, 'display_config', [
    'layout' => 'split',
    'audience' => 'all',
    'auto_rotate' => true,
    'ticker_enabled' => true,
    'ticker_speed' => 24,
]);

$layout = in_array((string) ($displayConfig['layout'] ?? 'split'), ['split', 'full', 'cards'], true)
    ? (string) $displayConfig['layout'] : 'split';
$audience = in_array(strtolower((string) ($displayConfig['audience'] ?? 'all')), ['all', 'public', 'teachers'], true)
    ? strtolower((string) $displayConfig['audience']) : 'all';
$autoRotate = !empty($displayConfig['auto_rotate']);
$tickerEnabled = !empty($displayConfig['ticker_enabled']);
$tickerSpeed = max(8, min(90, (int) ($displayConfig['ticker_speed'] ?? 24)));

$activeAnnouncements = getDisplayActiveAnnouncements($db);
$tickerText = buildDisplayTickerString($activeAnnouncements);
$topTickerLevel = !empty($activeAnnouncements) ? (string) $activeAnnouncements[0]['level'] : 'info';

$sql = "SELECT `id`, `title`, `badge`, `body`, `image_url`, `duration_sec`, `audience`
        FROM `mosaic_slides` WHERE `visible` = 1";
if ($audience === 'public') {
    $sql .= " AND `audience` IN ('both', 'public')";
} elseif ($audience === 'teachers') {
    $sql .= " AND `audience` IN ('both', 'teachers')";
}
$sql .= " ORDER BY `sort_order` ASC, `id` ASC";
$slides = $db->query($sql)->fetchAll();

if (empty($slides)) {
    $slides = [[
        'id' => 'default_slide',
        'title' => 'Willkommen am Mosaic Monitor',
        'badge' => 'Info',
        'body' => 'Aktuelle Hinweise und Termine werden hier automatisch angezeigt.',
        'image_url' => '',
        'duration_sec' => 12,
        'audience' => 'both',
    ]];
}

$evStmt = $db->prepare(
    "SELECT `id`, `title`, `event_date`, `start_time`, `end_time`, `location`, `category`
     FROM `mosaic_events`
     WHERE `event_date` >= :today
     ORDER BY `event_date` ASC, `start_time` ASC
     LIMIT 8"
);
$evStmt->execute([':today' => date('Y-m-d')]);
$upcomingEvents = $evStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mosaic Monitor</title>
<style>
  :root {
    --bg: #16101d;
    --panel: #22192d;
    --ink: #fdf9ff;
    --muted: rgba(253, 249, 255, 0.72);
    --accent: #d94b76;
    --line: rgba(255, 255, 255, 0.12);
  }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    font-family: system-ui, -apple-system, sans-serif;
    background: var(--bg);
    color: var(--ink);
    overflow-x: hidden;
  }
  .kiosk-ticker-bar {
    display: flex; align-items: center; gap: 14px;
    padding: 10px 18px;
    background: #3b1d4a; color: #fff;
    border-bottom: 1px solid var(--line);
    overflow: hidden;
  }
  .kiosk-ticker-bar--warning { background: #7a4900; }
  .kiosk-ticker-bar--urgent { background: #8e1e48; }
  .kiosk-ticker-badge {
    flex: 0 0 auto; padding: 4px 10px; border-radius: 999px;
    background: rgba(255,255,255,0.18); font-weight: 700; font-size: 0.85rem;
  }
  .kiosk-ticker-viewport { flex: 1; overflow: hidden; white-space: nowrap; }
  .kiosk-ticker-track {
    display: inline-flex;
    animation: kioskMarquee var(--ticker-dur, 24s) linear infinite;
  }
  .kiosk-ticker-group { display: inline-flex; padding-right: 48px; }
  .kiosk-ticker-item { font-weight: 600; font-size: 1rem; }
  @keyframes kioskMarquee {
    0% { transform: translateX(0); }
    100% { transform: translateX(-50%); }
  }
  .main-grid {
    flex: 1;
    display: grid;
    grid-template-columns: 2fr 1fr;
    gap: 20px;
    padding: 20px;
  }
  body.layout-full .main-grid { grid-template-columns: 1fr; }
  .slide-stage, .side-panel {
    background: var(--panel);
    border: 1px solid var(--line);
    border-radius: 18px;
    padding: 24px;
  }
  .slide-badge {
    display: inline-block; padding: 4px 12px; border-radius: 999px;
    background: var(--accent); color: #fff; font-weight: 700; font-size: 0.85rem; margin-bottom: 12px;
  }
  .slide-title { margin: 0 0 12px; font-size: clamp(1.8rem, 3.4vw, 2.8rem); line-height: 1.15; }
  .slide-body { font-size: clamp(1.05rem, 1.7vw, 1.35rem); line-height: 1.55; color: var(--muted); white-space: pre-line; }
  .slide-img { max-width: 100%; max-height: 320px; border-radius: 12px; margin-top: 16px; object-fit: cover; }
  .slide-footer {
    margin-top: 20px; padding-top: 14px; border-top: 1px solid var(--line);
    display: flex; align-items: center; justify-content: space-between; gap: 12px;
  }
  .btn-nav {
    background: rgba(255,255,255,0.1); color: #fff; border: 1px solid var(--line);
    border-radius: 10px; padding: 8px 14px; font: inherit; font-weight: 600; cursor: pointer;
  }
  .kiosk-ev { padding: 12px 0; border-bottom: 1px solid var(--line); }
  .kiosk-ev:last-child { border-bottom: 0; }
  @media (max-width: 900px) {
    .main-grid { grid-template-columns: 1fr; }
  }
</style>
</head>
<body class="layout-<?= dh($layout) ?>">
  <div
    id="kioskTickerBar"
    class="kiosk-ticker-bar kiosk-ticker-bar--<?= dh($topTickerLevel) ?>"
    style="--ticker-dur: <?= (int) $tickerSpeed ?>s; <?= ($tickerEnabled && $tickerText !== '') ? '' : 'display:none;' ?>"
  >
    <span class="kiosk-ticker-badge">Aktuell</span>
    <div class="kiosk-ticker-viewport">
      <div id="kioskTickerTrack" class="kiosk-ticker-track">
        <span class="kiosk-ticker-group"><span class="kiosk-ticker-item"><?= dh($tickerText) ?></span></span>
        <span class="kiosk-ticker-group" aria-hidden="true"><span class="kiosk-ticker-item"><?= dh($tickerText) ?></span></span>
      </div>
    </div>
  </div>

  <div class="main-grid">
    <section class="slide-stage">
      <span id="slideBadge" class="slide-badge"><?= dh((string) ($slides[0]['badge'] ?? 'Info')) ?></span>
      <h1 id="slideTitle" class="slide-title"><?= dh((string) ($slides[0]['title'] ?? '')) ?></h1>
      <div id="slideBody" class="slide-body"><?= dh((string) ($slides[0]['body'] ?? '')) ?></div>
      <img id="slideImage" class="slide-img" src="<?= dh((string) ($slides[0]['image_url'] ?? '')) ?>" alt="" style="<?= empty($slides[0]['image_url']) ? 'display:none;' : '' ?>">
      <div class="slide-footer">
        <span id="slideCounter" style="color:var(--muted); font-size:0.95rem;">Folie 1 von <?= count($slides) ?></span>
        <div style="display:flex; gap:8px;">
          <button type="button" id="prevSlideBtn" class="btn-nav">Zurück</button>
          <button type="button" id="nextSlideBtn" class="btn-nav">Weiter</button>
        </div>
      </div>
    </section>

    <?php if ($layout !== 'full'): ?>
    <aside class="side-panel">
      <h2 style="margin:0 0 12px; font-size:1.3rem;">Nächste Termine</h2>
      <div id="kioskEventsList">
        <?php if (empty($upcomingEvents)): ?>
          <p style="margin:0; opacity:0.75; font-size:0.92rem;">Keine anstehenden Termine eingetragen.</p>
        <?php else: ?>
          <?php foreach ($upcomingEvents as $ev): ?>
            <div class="kiosk-ev">
              <div style="font-size:0.8rem; opacity:0.75;">
                <?= dh((string) $ev['event_date']) ?>
                <?= !empty($ev['start_time']) ? ' · ' . dh((string) $ev['start_time']) : '' ?>
              </div>
              <strong><?= dh((string) $ev['title']) ?></strong>
              <?php if (!empty($ev['location'])): ?>
                <div style="font-size:0.84rem; opacity:0.8;"><?= dh((string) $ev['location']) ?></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </aside>
    <?php endif; ?>
  </div>

<script>
(function () {
  const CLIENT_VERSION = <?= json_encode(MOSAIC_APP_VERSION, JSON_UNESCAPED_SLASHES) ?>;
  const AUTO_ROTATE = <?= $autoRotate ? 'true' : 'false' ?>;
  const slides = <?= json_encode(array_map(static function (array $s): array {
      return [
          'id' => (string) ($s['id'] ?? ''),
          'title' => (string) ($s['title'] ?? ''),
          'badge' => (string) ($s['badge'] ?? 'Info'),
          'body' => (string) ($s['body'] ?? ''),
          'image' => !empty($s['image_url']) ? (string) $s['image_url'] : null,
          'duration' => max(4, min(120, (int) ($s['duration_sec'] ?? 12))),
          'audience' => (string) ($s['audience'] ?? 'both'),
      ];
  }, $slides), JSON_UNESCAPED_UNICODE) ?>;

  let idx = 0;
  let timerId = null;

  const badgeEl = document.getElementById('slideBadge');
  const titleEl = document.getElementById('slideTitle');
  const bodyEl = document.getElementById('slideBody');
  const imgEl = document.getElementById('slideImage');
  const counterEl = document.getElementById('slideCounter');
  const prevBtn = document.getElementById('prevSlideBtn');
  const nextBtn = document.getElementById('nextSlideBtn');

  function renderSlide(i) {
    if (!slides.length) return;
    idx = ((i % slides.length) + slides.length) % slides.length;
    const s = slides[idx];
    if (badgeEl) badgeEl.textContent = s.badge || 'Info';
    if (titleEl) titleEl.textContent = s.title || '';
    if (bodyEl) bodyEl.textContent = s.body || '';
    if (imgEl) {
      if (s.image) {
        imgEl.src = s.image;
        imgEl.style.display = '';
      } else {
        imgEl.removeAttribute('src');
        imgEl.style.display = 'none';
      }
    }
    if (counterEl) counterEl.textContent = 'Folie ' + (idx + 1) + ' von ' + slides.length;
  }

  function scheduleNext() {
    if (timerId) clearTimeout(timerId);
    if (!AUTO_ROTATE || slides.length <= 1) return;
    const sec = slides[idx] && slides[idx].duration ? slides[idx].duration : 12;
    timerId = setTimeout(function () {
      renderSlide(idx + 1);
      scheduleNext();
    }, sec * 1000);
  }

  if (prevBtn) prevBtn.addEventListener('click', function () { renderSlide(idx - 1); scheduleNext(); });
  if (nextBtn) nextBtn.addEventListener('click', function () { renderSlide(idx + 1); scheduleNext(); });

  renderSlide(0);
  scheduleNext();

  const tickerBarEl = document.getElementById('kioskTickerBar');
  const tickerTrackEl = document.getElementById('kioskTickerTrack');
  const eventsListEl = document.getElementById('kioskEventsList');

  function escapeHtml(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function buildTickerString(announcements) {
    if (!Array.isArray(announcements) || announcements.length === 0) return '';
    return announcements
      .map(function (a) {
        const t = String(a.title || '').trim();
        const b = String(a.text || '').replace(/\s+/g, ' ').trim();
        return (t ? t + ': ' : '') + b;
      })
      .filter(Boolean)
      .join('   ///   ');
  }

  window.addEventListener('mosaic:data-updated', function (ev) {
    const payload = ev && ev.detail ? ev.detail : null;
    if (!payload || !payload.ok) return;

    if (payload.app_version && payload.app_version !== CLIENT_VERSION) {
      window.location.reload();
      return;
    }

    const nextLayout = payload.display_config && payload.display_config.layout ? String(payload.display_config.layout) : 'split';
    if (nextLayout !== <?= json_encode($layout, JSON_UNESCAPED_SLASHES) ?>) {
      window.location.reload();
      return;
    }

    const activeAnns = Array.isArray(payload.announcements) ? payload.announcements : [];
    const tickerEnabledNow = payload.display_config ? Boolean(payload.display_config.ticker_enabled) : true;
    const newTickerText = buildTickerString(activeAnns);
    if (tickerBarEl && tickerTrackEl) {
      if (!tickerEnabledNow || !newTickerText) {
        tickerBarEl.style.display = 'none';
      } else {
        tickerBarEl.style.display = '';
        const topLevel = activeAnns[0] && activeAnns[0].level ? activeAnns[0].level : 'info';
        tickerBarEl.className = 'kiosk-ticker-bar kiosk-ticker-bar--' + topLevel;
        const safeText = escapeHtml(newTickerText);
        tickerTrackEl.innerHTML =
          '<span class="kiosk-ticker-group"><span class="kiosk-ticker-item">' + safeText + '</span></span>' +
          '<span class="kiosk-ticker-group" aria-hidden="true"><span class="kiosk-ticker-item">' + safeText + '</span></span>';
      }
    }

    if (eventsListEl && Array.isArray(payload.upcoming_events)) {
      if (payload.upcoming_events.length === 0) {
        eventsListEl.innerHTML = '<p style="margin:0; opacity:0.75; font-size:0.92rem;">Keine anstehenden Termine eingetragen.</p>';
      } else {
        eventsListEl.innerHTML = payload.upcoming_events.map(function (e) {
          const timePart = e.start_time ? ' · ' + escapeHtml(e.start_time) : '';
          const locPart = e.location ? '<div style="font-size:0.84rem; opacity:0.8;">' + escapeHtml(e.location) + '</div>' : '';
          return '<div class="kiosk-ev">' +
            '<div style="font-size:0.8rem; opacity:0.75;">' + escapeHtml(e.event_date) + timePart + '</div>' +
            '<strong>' + escapeHtml(e.title) + '</strong>' +
            locPart +
            '</div>';
        }).join('');
      }
    }

    if (Array.isArray(payload.slides) && payload.slides.length > 0) {
      const mappedSlides = payload.slides.map(function (s) {
        return {
          id: String(s.id || ''),
          title: String(s.title || ''),
          badge: String(s.badge || 'Info'),
          body: String(s.body || ''),
          image: s.image_url ? String(s.image_url) : null,
          duration: Math.max(4, Math.min(120, Number(s.duration_sec || 12))),
          audience: String(s.audience || 'both')
        };
      });
      slides.length = 0;
      mappedSlides.forEach(function (item) { slides.push(item); });
      idx = idx % slides.length;
      renderSlide(idx);
      scheduleNext();
    }
  });
})();
</script>
<?= mosaicRenderAutoSyncScript('api_sync.php', 5000, false) ?>
</body>
</html>