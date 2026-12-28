<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();
if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#7254c6">
  <title>STAVO – Offline</title>
  <link rel="manifest" href="manifest.webmanifest">
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<main class="container" style="max-width:620px;margin:48px auto;">
  <section class="surface">
    <span class="tag">PWA</span>
    <h1 style="margin:10px 0 6px;color:var(--stavo-plum);">STAVO ist offline</h1>
    <p style="color:var(--stavo-muted);">Die Verbindung zum Server ist nicht verfügbar. Bereits gespeicherte Seiten bleiben erreichbar, sobald die Verbindung wieder hergestellt ist.</p>
    <button id="offlineReloadButton" class="btn" type="button" style="background:var(--stavo-wine);color:#fff;">Erneut verbinden</button>
  </section>
</main>
<script src="assets/pwa.js" defer></script>
</body>
</html>
