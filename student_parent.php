<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();
$csrfToken = mosaicCsrfToken('mosaic_sp_csrf');

$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['sp_action'] ?? '') === 'submit_support_request') {
    if (!mosaicVerifyCsrf('mosaic_sp_csrf')) {
        $error = 'Sicherheitstoken ungültig.';
    } else {
        $topic = trim((string) ($_POST['topic_category'] ?? 'Gespräch / Austausch'));
        $msg = trim((string) ($_POST['message'] ?? ''));
        $isAnon = !empty($_POST['is_anonymous']) ? 1 : 0;
        $reqUser = $isAnon ? null : (trim((string) ($_POST['requester_label'] ?? '')) ?: null);

        if ($msg === '') {
            $error = 'Bitte eine Nachricht eingeben.';
        } else {
            $srId = 'sr_' . bin2hex(random_bytes(5));
            $db->prepare(
                "INSERT INTO `mosaic_support_requests` (`id`, `requester_user`, `is_anonymous`, `assigned_to`, `topic_category`, `message`, `status`)
                 VALUES (:id, :req, :anon, '', :cat, :msg, 'open')"
            )->execute([
                ':id' => $srId,
                ':req' => $reqUser,
                ':anon' => $isAnon,
                ':cat' => $topic !== '' ? $topic : 'Gespräch / Austausch',
                ':msg' => $msg,
            ]);
            mosaicWriteAuditLog($db, $reqUser ?? 'anonym', 'support.create', 'support_request', $srId, $topic);
            $notice = 'Deine Anfrage wurde an das Safe-Space-Team übermittelt.';
        }
    }
}

$studentEntries = $db->query(
    "SELECT `entry_date`, `slot_label`, `group_or_class`, `room_label`, `mood_tag`, `topic_summary`, `notes`
     FROM `mosaic_classbook_entries`
     WHERE `visible_to_students` = 1
     ORDER BY `entry_date` DESC, `created_at` DESC
     LIMIT 15"
)->fetchAll();

$parentEntries = $db->query(
    "SELECT `entry_date`, `slot_label`, `group_or_class`, `room_label`, `mood_tag`, `topic_summary`, `notes`
     FROM `mosaic_classbook_entries`
     WHERE `visible_to_parents` = 1
     ORDER BY `entry_date` DESC, `created_at` DESC
     LIMIT 15"
)->fetchAll();

$esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Mosaic · Schüler &amp; Eltern</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="index.php">
        <img src="assets/mosaic-badge.png" alt="Mosaic Logo">
        <div>
          <div class="brand-name">Mosaic · Schüler &amp; Eltern</div>
          <div class="brand-sub">Freigegebene Infos &amp; Gesprächsanfrage</div>
        </div>
      </a>
      <nav class="nav-links">
        <a class="btn" href="index.php">Startseite</a>
        <a class="btn" href="display.php">Display</a>
        <a class="btn btn-primary" href="mosaic_hub.php">Team-Hub</a>
      </nav>
    </div>
  </header>

  <main class="container" style="padding-top:24px; padding-bottom:36px; display:grid; gap:20px;">
    <?php if ($notice !== ''): ?><div class="alert-ok"><?= $esc($notice) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert-err"><?= $esc($error) ?></div><?php endif; ?>

    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:20px; align-items:start;">
      <section class="surface">
        <h1 style="margin:0 0 10px; color:var(--mosaic-plum); font-size:1.3rem;">Gesprächs- oder Themenanfrage</h1>
        <p style="margin:0 0 14px; font-size:0.92rem; color:var(--mosaic-muted);">
          Du kannst dich gerne mit einem Anliegen oder Thema an unser Team wenden – auf Wunsch auch anonym.
        </p>
        <form method="post" class="stack-form">
          <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
          <input type="hidden" name="sp_action" value="submit_support_request">
          <label>Themenbereich
            <select name="topic_category">
              <option value="Gespräch / Austausch">Gespräch / Austausch</option>
              <option value="Schulalltag / Stress">Schulalltag / Stress</option>
              <option value="Projekt- / Raumidee">Projekt- / Raumidee</option>
              <option value="Eltern-Rückfrage">Eltern-Rückfrage</option>
            </select>
          </label>
          <label>Name / Hinweis (optional, falls nicht anonym)
            <input type="text" name="requester_label" placeholder="z. B. Vorname oder Klasse">
          </label>
          <label style="display:flex; gap:8px; align-items:center; font-weight:500;">
            <input type="checkbox" name="is_anonymous" value="1">
            Anfrage anonym absenden
          </label>
          <label>Nachricht
            <textarea name="message" rows="4" required placeholder="Worüber möchtest du sprechen oder was möchtest du mitteilen?"></textarea>
          </label>
          <button class="btn btn-primary" type="submit">Anfrage absenden</button>
        </form>
      </section>

      <section class="surface" style="display:grid; gap:16px;">
        <div>
          <h2 style="margin:0 0 8px; color:var(--mosaic-plum); font-size:1.1rem;">Für Schüler/innen freigegebene Einträge</h2>
          <?php if (empty($studentEntries)): ?>
            <p style="margin:0; font-size:0.88rem; color:var(--mosaic-muted);">Aktuell keine freigegebenen Einträge vorhanden.</p>
          <?php else: ?>
            <div style="display:grid; gap:8px;">
              <?php foreach ($studentEntries as $en): ?>
                <div style="border:1px solid var(--mosaic-line); border-radius:10px; padding:10px; font-size:0.88rem;">
                  <strong><?= $esc((string) $en['entry_date']) ?> · <?= $esc((string) $en['topic_summary']) ?></strong>
                  <div style="font-size:0.78rem; color:var(--mosaic-muted);"><?= $esc((string) $en['group_or_class']) ?> · <?= $esc((string) $en['mood_tag']) ?></div>
                  <?php if (trim((string) ($en['notes'] ?? '')) !== ''): ?>
                    <p style="margin:6px 0 0;"><?= nl2br($esc((string) $en['notes'])) ?></p>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>

        <div>
          <h2 style="margin:0 0 8px; color:var(--mosaic-plum); font-size:1.1rem;">Für Eltern freigegebene Einträge</h2>
          <?php if (empty($parentEntries)): ?>
            <p style="margin:0; font-size:0.88rem; color:var(--mosaic-muted);">Aktuell keine elternrelevanten Einträge vorhanden.</p>
          <?php else: ?>
            <div style="display:grid; gap:8px;">
              <?php foreach ($parentEntries as $pe): ?>
                <div style="border:1px solid var(--mosaic-line); border-radius:10px; padding:10px; font-size:0.88rem;">
                  <strong><?= $esc((string) $pe['entry_date']) ?> · <?= $esc((string) $pe['topic_summary']) ?></strong>
                  <div style="font-size:0.78rem; color:var(--mosaic-muted);"><?= $esc((string) $pe['group_or_class']) ?></div>
                  <?php if (trim((string) ($pe['notes'] ?? '')) !== ''): ?>
                    <p style="margin:6px 0 0;"><?= nl2br($esc((string) $pe['notes'])) ?></p>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </section>
    </div>
  </main>

  <?= mosaicRenderAutoSyncScript('api_sync.php', 15000, false) ?>
</body>
</html>