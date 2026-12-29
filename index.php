<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();

if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function safeUrl(string $url): ?string
{
    $u = trim($url);
    if ($u === '') {
        return null;
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $u)) {
        return null;
    }
    if (str_starts_with($u, '#')) {
        return $u;
    }
    if (str_starts_with($u, '/') && !str_starts_with($u, '//')) {
        return $u;
    }
    if (str_starts_with($u, './')) {
        return $u;
    }
    $parts = parse_url($u);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    return in_array($scheme, ['http', 'https'], true) ? $u : null;
}

function resolveSafeAssetPath(string $rawPath): ?string
{
    $p = trim($rawPath);
    if ($p === '') {
        return null;
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $p) || preg_match('#^(https?:)?//#i', $p) || str_contains($p, '..') || str_contains($p, '\\')) {
        return null;
    }
    $clean = ltrim($p, '/');
    if ($clean === '') {
        return null;
    }
    $baseReal = realpath(__DIR__);
    $fullReal = realpath(__DIR__ . '/' . $clean);
    if ($baseReal === false || $fullReal === false || !str_starts_with($fullReal, $baseReal . DIRECTORY_SEPARATOR) || !is_file($fullReal)) {
        return null;
    }
    return $clean;
}

$db = stavoDb();
$savedAppVersion = stavoSyncAppVersion($db, STAVO_APP_VERSION);

$metaRows = $db->query("SELECT `meta_key`, `meta_value` FROM `stavo_meta`")->fetchAll();
$metaMap = [];
foreach ($metaRows as $r) {
    $decoded = json_decode((string) $r['meta_value'], true);
    $metaMap[(string) $r['meta_key']] = is_array($decoded) ? $decoded : [];
}

$settings = array_merge([
    'site_title' => 'STAVO',
    'school_line' => 'Schulname im Team-Studio eintragen',
    'hero_eyebrow' => 'STAVO · Information · Organisation',
    'hero_title' => 'STAVO – dein Portal für die Schule',
    'hero_lead' => 'Schulweite Informationen, Termine, Stunden- und Vertretungsplan sowie interne Abläufe an einem Ort.',
    'accent_primary' => '#7254c6',
    'accent_secondary' => '#4f397f',
    'legal_note' => 'Impressum und Datenschutz bitte für den jeweiligen Schulstandort ergänzen.',
    'logo_mode' => 'own',
    'own_logo_path' => 'assets/STAVO Logo.png',
    'own_logo_label' => 'STAVO',
    'school_logo_path' => '',
    'school_logo_label' => 'Schule',
    'school_country' => 'DE',
    'school_timezone' => 'Europe/Berlin',
    'school_locale' => 'de-DE',
], $metaMap['settings'] ?? []);

$logoMode = in_array((string) ($settings['logo_mode'] ?? 'none'), ['both', 'own', 'school', 'none'], true)
    ? (string) $settings['logo_mode']
    : 'none';
$ownLogoFile = resolveSafeAssetPath((string) ($settings['own_logo_path'] ?? ''));
$schoolLogoFile = resolveSafeAssetPath((string) ($settings['school_logo_path'] ?? ''));
$showOwnLogo = ($logoMode === 'both' || $logoMode === 'own') && $ownLogoFile !== null;
$showSchoolLogo = ($logoMode === 'both' || $logoMode === 'school') && $schoolLogoFile !== null;

$announcementData = $metaMap['announcement'] ?? [];
$announcements = [];
if (isset($announcementData['announcements']) && is_array($announcementData['announcements'])) {
    foreach ($announcementData['announcements'] as $item) {
        if (is_array($item)) {
            $announcements[] = array_merge([
                'enabled' => false,
                'level' => 'info',
                'title' => '',
                'text' => '',
                'cta_label' => '',
                'cta_url' => '',
            ], $item);
        }
    }
}
if ($announcements === []) {
    $announcements[] = array_merge([
        'enabled' => false,
        'level' => 'info',
        'title' => '',
        'text' => '',
        'cta_label' => '',
        'cta_url' => '',
    ], $announcementData);
}

$blocks = $db->query(
    "SELECT `id`, `block_type`, `title`, `subtitle`, `body`, `items_json`
     FROM `stavo_blocks`
     WHERE `visible` = 1
     ORDER BY `sort_order` ASC, `id` ASC"
)->fetchAll();

$events = $db->query(
    "SELECT `id`, `title`, `event_date`, `start_time`, `end_time`, `location`, `category`, `description`
     FROM `stavo_events`
     ORDER BY `event_date` ASC, `start_time` ASC"
)->fetchAll();
$todayDate = date('Y-m-d');
$upcomingEvents = array_values(array_filter(
    $events,
    static fn(array $event): bool => (string) $event['event_date'] >= $todayDate
));

$ym = (string) ($_GET['ym'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
    $ym = date('Y-m');
}
$firstTs = strtotime($ym . '-01') ?: strtotime(date('Y-m-01'));
$year = (int) date('Y', $firstTs);
$month = (int) date('n', $firstTs);
$daysInMonth = (int) date('t', $firstTs);
$startWeekday = (int) date('N', $firstTs);
$prevYm = date('Y-m', strtotime('-1 month', $firstTs));
$nextYm = date('Y-m', strtotime('+1 month', $firstTs));

$eventDatesSet = [];
foreach ($events as $ev) {
    $eventDatesSet[(string) $ev['event_date']] = true;
}

$p1 = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $settings['accent_primary']) ? (string) $settings['accent_primary'] : '#7254c6';
$p2 = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $settings['accent_secondary']) ? (string) $settings['accent_secondary'] : '#4f397f';
$faviconPath = $ownLogoFile ?? $schoolLogoFile;
$socialImage = resolveSafeAssetPath('assets/STAVO Banner.png') ?? $ownLogoFile ?? $schoolLogoFile;

$a11y = $_SESSION['stavo_a11y'] ?? [];
$bodyClasses = [];
if (!empty($a11y['large_text'])) {
    $bodyClasses[] = 'a11y-large-text';
}
if (!empty($a11y['high_contrast'])) {
    $bodyClasses[] = 'a11y-high-contrast';
}
if (!empty($a11y['reduced_motion'])) {
    $bodyClasses[] = 'a11y-reduced-motion';
}
?>
<!doctype html>
<html lang="de" data-locale="<?= h((string) ($settings['school_locale'] ?? 'de-DE')) ?>" data-timezone="<?= h((string) ($settings['school_timezone'] ?? 'Europe/Berlin')) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#7254c6">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <meta name="mobile-web-app-capable" content="yes">
  <link rel="manifest" href="manifest.webmanifest">
  <title><?= h((string) $settings['site_title']) ?> (v<?= h($savedAppVersion) ?>)</title>
  <meta name="description" content="<?= h((string) $settings['hero_lead']) ?>">
  <meta property="og:title" content="<?= h((string) $settings['site_title']) ?>">
  <meta property="og:description" content="<?= h((string) $settings['hero_lead']) ?>">
  <?php if ($socialImage !== null): ?>
    <meta property="og:image" content="<?= h($socialImage) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:image" content="<?= h($socialImage) ?>">
  <?php endif; ?>
  <link rel="stylesheet" href="assets/style.css">
  <?php if ($faviconPath !== null): ?>
    <link rel="icon" href="<?= h($faviconPath) ?>">
    <link rel="apple-touch-icon" href="<?= h($faviconPath) ?>">
  <?php endif; ?>
  <style>
    :root {
      --stavo-wine: <?= h($p1) ?>;
      --stavo-plum: <?= h($p2) ?>;
    }
    body.a11y-large-text { font-size: 1.12rem; }
    body.a11y-high-contrast .surface,
    body.a11y-high-contrast .event-card,
    body.a11y-high-contrast .info-card,
    body.a11y-high-contrast .faq-item {
      background: #ffffff;
      color: #0b090d;
      border: 2px solid #0b090d;
    }
    body.a11y-reduced-motion *,
    body.a11y-reduced-motion *::before,
    body.a11y-reduced-motion *::after {
      animation: none !important;
      transition: none !important;
      scroll-behavior: auto !important;
    }
    .hero-card {
      background:
        linear-gradient(90deg, var(--stavo-plum) 0%, rgba(79, 57, 127, 0.96) 48%, rgba(18, 6, 30, 0.24) 100%),
        url("assets/STAVO Banner.png") right center / auto 100% no-repeat,
        linear-gradient(135deg, var(--stavo-wine), var(--stavo-plum));
    }
    @media (max-width: 640px) {
      .hero-card {
        background:
          linear-gradient(90deg, rgba(79, 57, 127, 0.97), rgba(79, 57, 127, 0.84)),
          url("assets/STAVO Banner.png") center / cover no-repeat,
          linear-gradient(135deg, var(--stavo-wine), var(--stavo-plum));
      }
    }
  </style>
</head>
<body class="homepage <?= h(implode(' ', $bodyClasses)) ?>">
<header class="site-header">
  <div class="container header-inner">
    <div class="brand-cluster">
      <a class="brand-link" href="index.php">
        <?php if ($showOwnLogo): ?>
          <img class="brand-img" src="<?= h($ownLogoFile) ?>" alt="<?= h((string) $settings['own_logo_label']) ?>" width="42" height="42">
        <?php elseif ($logoMode === 'none' || (!$showOwnLogo && !$showSchoolLogo)): ?>
          <span class="brand-mark" aria-hidden="true">S</span>
        <?php endif; ?>
        <span>
          <?= h((string) $settings['site_title']) ?> <span class="version-pill">v<?= h($savedAppVersion) ?></span>
          <span class="brand-sub"><?= h((string) $settings['school_line']) ?></span>
        </span>
      </a>
      <?php if ($showSchoolLogo): ?>
        <span class="brand-logo-badge">
          <img src="<?= h($schoolLogoFile) ?>" alt="<?= h((string) $settings['school_logo_label']) ?>" width="30" height="30">
          <span><?= h((string) $settings['school_logo_label']) ?></span>
        </span>
      <?php endif; ?>
    </div>
    <nav aria-label="Hauptnavigation">
      <ul class="nav-list">
        <li><a href="#kalender">Termine</a></li>
        <li><a href="#bereiche">Bereiche</a></li>
        <?php if ($blocks !== []): ?>
          <li><a href="#inhalte">Weitere Inhalte</a></li>
        <?php endif; ?>
        <li><a href="plan.php">Stundenplan</a></li>
        <li><a href="stavo_hub.php">Kommunikation &amp; Hilfe</a></li>
        <li><a href="handbook.php">Handbuch</a></li>
        <li><a class="nav-pill" href="admin.php">Team-Studio</a></li>
        <li><button id="pwaInstallButton" class="btn nav-install-button" type="button" hidden>STAVO installieren</button></li>
      </ul>
    </nav>
  </div>
</header>

<main class="container">
  <?php foreach ($announcements as $announcement):
      if (empty($announcement['enabled']) || ((string) $announcement['title'] === '' && (string) $announcement['text'] === '')) continue;
      $lvl = in_array($announcement['level'] ?? '', ['info', 'warning', 'urgent'], true) ? (string) $announcement['level'] : 'info';
      $ctaHref = safeUrl((string) ($announcement['cta_url'] ?? ''));
  ?>
    <aside class="announcement announcement--<?= h($lvl) ?>" aria-label="Sonderankündigung">
      <div style="min-width:0;">
        <?php if ((string) $announcement['title'] !== ''): ?>
          <strong><?= h((string) $announcement['title']) ?></strong>
        <?php endif; ?>
        <?php if ((string) $announcement['text'] !== ''): ?>
          <div><?= nl2br(h((string) $announcement['text'])) ?></div>
        <?php endif; ?>
      </div>
      <?php if ($ctaHref !== null && (string) ($announcement['cta_label'] ?? '') !== ''): ?>
        <a class="btn btn-light" href="<?= h($ctaHref) ?>"><?= h((string) $announcement['cta_label']) ?></a>
      <?php endif; ?>
    </aside>
  <?php endforeach; ?>

  <section class="hero">
    <div class="hero-card">
      <span class="hero-eyebrow"><?= h((string) $settings['hero_eyebrow']) ?></span>
      <h1><?= h((string) $settings['hero_title']) ?></h1>
      <p><?= h((string) $settings['hero_lead']) ?></p>
      <div class="home-hero-actions">
        <a class="btn btn-light" href="plan.php">Stunden- &amp; Vertretungsplan</a>
        <a class="btn btn-outline-light" href="#kalender">Termine ansehen</a>
      </div>
    </div>
  </section>

  <section id="bereiche" class="section home-links" aria-labelledby="home-links-heading">
    <div class="section-head">
      <h2 id="home-links-heading">Direkt zu den Bereichen</h2>
      <p>Wähle den passenden Einstieg für deinen Schulalltag.</p>
    </div>
    <div class="home-quick-grid">
      <a class="home-quick-card" href="student_parent.php">
        <span class="home-quick-kicker">Schüler &amp; Eltern</span>
        <strong>Klassenbuch &amp; Informationen</strong>
        <span class="home-quick-description">Freigegebene Einträge und schulische Informationen ansehen.</span>
        <span class="home-quick-arrow" aria-hidden="true">↗</span>
      </a>
      <a class="home-quick-card" href="teachers.php">
        <span class="home-quick-kicker">Lehrkräfte</span>
        <strong>Lehrer-Portal</strong>
        <span class="home-quick-description">Interne Werkzeuge und Informationen für Lehrkräfte.</span>
        <span class="home-quick-arrow" aria-hidden="true">↗</span>
      </a>
      <a class="home-quick-card" href="plan.php">
        <span class="home-quick-kicker">Schulbetrieb</span>
        <strong>Stunden- &amp; Vertretungsplan</strong>
        <span class="home-quick-description">Unterrichtszeiten, Doppelstunden und Vertretungen für alle Klassen.</span>
        <span class="home-quick-arrow" aria-hidden="true">↗</span>
      </a>
      <a class="home-quick-card" href="stavo_hub.php">
        <span class="home-quick-kicker">Kommunikation</span>
        <strong>Nachrichten &amp; Dateien</strong>
        <span class="home-quick-description">Interne Nachrichten, bereitgestellte Dateien und schulische Hilfen.</span>
        <span class="home-quick-arrow" aria-hidden="true">↗</span>
      </a>
      <a class="home-quick-card" href="display.php">
        <span class="home-quick-kicker">Anzeige</span>
        <strong>Monitor-Board</strong>
        <span class="home-quick-description">Aktuelle Hinweise und Informationen auf einen Blick.</span>
        <span class="home-quick-arrow" aria-hidden="true">↗</span>
      </a>
    </div>
  </section>

  <section id="kalender" class="section">
    <div class="section-head">
      <h2>Kalender &amp; kommende Termine</h2>
      <p>Wichtige schulweite Termine im Überblick.</p>
    </div>

    <div class="calendar-layout">
      <div class="surface home-calendar">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
          <strong><?= h(stavoFormatMonthYear($firstTs)) ?></strong>
          <div style="display:flex; gap:6px;">
            <a class="btn btn-outline-light" style="color:var(--stavo-ink); border-color:var(--stavo-line); padding:5px 10px;" href="?ym=<?= h($prevYm) ?>#kalender">←</a>
            <a class="btn btn-outline-light" style="color:var(--stavo-ink); border-color:var(--stavo-line); padding:5px 10px;" href="?ym=<?= h(date('Y-m')) ?>#kalender">Heute</a>
            <a class="btn btn-outline-light" style="color:var(--stavo-ink); border-color:var(--stavo-line); padding:5px 10px;" href="?ym=<?= h($nextYm) ?>#kalender">→</a>
          </div>
        </div>

        <div class="mini-cal-grid">
          <?php foreach (['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'] as $dow): ?>
            <div class="mini-cal-dow"><?= h($dow) ?></div>
          <?php endforeach; ?>
          <?php for ($i = 1; $i < $startWeekday; $i++): ?>
            <div class="mini-cal-day mini-cal-day--muted"></div>
          <?php endfor; ?>
          <?php for ($day = 1; $day <= $daysInMonth; $day++):
              $dStr = sprintf('%04d-%02d-%02d', $year, $month, $day);
              $hasEv = isset($eventDatesSet[$dStr]);
              $isToday = $dStr === $todayDate;
          ?>
            <div class="mini-cal-day <?= $hasEv ? 'mini-cal-day--event' : '' ?> <?= $isToday ? 'mini-cal-day--today' : '' ?>"
                 title="<?= $hasEv ? 'Termin am ' . h($dStr) : h($dStr) ?>"
                 <?= $isToday ? 'aria-current="date"' : '' ?>>
              <?= $day ?>
            </div>
          <?php endfor; ?>
        </div>
      </div>

      <div style="min-width:0;">
        <?php if (empty($upcomingEvents)): ?>
          <div class="surface home-empty-events">
            <p style="margin:0; color:var(--stavo-muted);">Zurzeit stehen keine kommenden Termine an.</p>
          </div>
        <?php else: ?>
          <div class="home-event-list" aria-label="Kommende Termine">
          <?php foreach ($upcomingEvents as $ev):
              $eventTimestamp = strtotime((string) $ev['event_date']);
              $eventHasDetails = (string) $ev['location'] !== '' || (string) $ev['description'] !== '';
          ?>
            <article class="home-event-item">
              <div class="home-event-summary">
                <time class="home-event-date" datetime="<?= h((string) $ev['event_date']) ?>">
                  <strong><?= $eventTimestamp !== false ? h(date('d', $eventTimestamp)) : h((string) $ev['event_date']) ?></strong>
                  <span><?= $eventTimestamp !== false ? h(date('m.Y', $eventTimestamp)) : '' ?></span>
                </time>
                <div class="home-event-main">
                  <div class="home-event-meta">
                    <?php if ((string) $ev['category'] !== ''): ?>
                      <span class="home-event-category"><?= h((string) $ev['category']) ?></span>
                    <?php endif; ?>
                    <?php if ((string) $ev['start_time'] !== ''): ?>
                      <span><?= h((string) $ev['start_time']) ?><?= (string) $ev['end_time'] !== '' ? '–' . h((string) $ev['end_time']) : '' ?></span>
                    <?php endif; ?>
                  </div>
                  <strong class="home-event-title"><?= h((string) $ev['title']) ?></strong>
                </div>
              </div>
              <?php if ($eventHasDetails): ?>
                <details class="home-event-details">
                  <summary>Details</summary>
                  <?php if ((string) $ev['location'] !== ''): ?>
                    <p><strong>Ort:</strong> <?= h((string) $ev['location']) ?></p>
                  <?php endif; ?>
                  <?php if ((string) $ev['description'] !== ''): ?>
                    <p><?= nl2br(h((string) $ev['description'])) ?></p>
                  <?php endif; ?>
                </details>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <?php if ($blocks !== []): ?>
  <div id="inhalte">
  <?php foreach ($blocks as $blk):
      $items = json_decode((string) ($blk['items_json'] ?? '[]'), true);
      if (!is_array($items)) {
          $items = [];
      }
      $bType = (string) ($blk['block_type'] ?? 'text');
  ?>
    <section id="block-<?= h((string) $blk['id']) ?>" class="section">
      <div class="section-head">
        <h2><?= h((string) $blk['title']) ?></h2>
        <?php if ((string) $blk['subtitle'] !== ''): ?>
          <p><?= h((string) $blk['subtitle']) ?></p>
        <?php endif; ?>
      </div>

      <?php if ((string) $blk['body'] !== ''): ?>
        <div class="surface" style="margin-bottom:16px;">
          <p style="margin:0;"><?= nl2br(h((string) $blk['body'])) ?></p>
        </div>
      <?php endif; ?>

      <?php if ($bType === 'cards' && !empty($items)): ?>
        <div class="cards-grid">
          <?php foreach ($items as $it): ?>
            <div class="info-card">
              <h3><?= h((string) ($it['title'] ?? '')) ?></h3>
              <?php if ((string) ($it['meta'] ?? '') !== ''): ?>
                <div class="card-meta"><?= h((string) ($it['meta'] ?? '')) ?></div>
              <?php endif; ?>
              <?php if ((string) ($it['text'] ?? '') !== ''): ?>
                <p style="margin:0; font-size:0.95rem;"><?= nl2br(h((string) ($it['text'] ?? ''))) ?></p>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php elseif ($bType === 'faq' && !empty($items)): ?>
        <div class="faq-list">
          <?php foreach ($items as $it): ?>
            <details class="faq-item">
              <summary><?= h((string) ($it['title'] ?? '')) ?></summary>
              <div style="margin-top:8px; color:var(--stavo-muted);">
                <?= nl2br(h((string) ($it['text'] ?? $it['meta'] ?? ''))) ?>
              </div>
            </details>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</main>

<footer class="site-footer">
  <div class="container footer-inner">
    <span><?= h((string) $settings['legal_note']) ?> · Version <?= h($savedAppVersion) ?></span>
    <span aria-live="off">
      <span data-stavo-live-date></span>
      <span data-stavo-live-clock></span>
    </span>
    <div style="display:flex; gap:14px; flex-wrap:wrap;">
      <a href="stavo_hub.php">Kommunikation &amp; Hilfe</a>
      <a href="portal_insights.php">Barrierefreiheit &amp; Kennzahlen</a>
      <a href="student_parent.php">Schüler &amp; Eltern</a>
      <a href="teachers.php">Lehrer-Portal</a>
      <a href="display.php">Monitor-Board</a>
      <a href="admin.php">Team-Login</a>
    </div>
  </div>
</footer>
<script nonce="<?= stavoCspNonce() ?>" src="assets/pwa.js" defer></script>
<script nonce="<?= stavoCspNonce() ?>" src="assets/localization.js" defer></script>
<?= stavoRenderAutoSyncScript('api_sync.php', 60000, true) ?>
</body>
</html>