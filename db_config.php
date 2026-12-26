<?php
declare(strict_types=1);

define('MOSAIC_APP_VERSION', '1.2.0');
define('MOSAIC_SCHEMA_VERSION', '1.2.0');

function mosaicStartSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

function mosaicGetConfigPath(): string
{
    return __DIR__ . '/mosaic_config.local.php';
}

function mosaicLoadLocalConfig(): array
{
    $path = mosaicGetConfigPath();
    if (!is_file($path)) {
        return [];
    }
    $cfg = require $path;
    return is_array($cfg) ? $cfg : [];
}

function mosaicIsConfigured(): bool
{
    $cfg = mosaicLoadLocalConfig();
    return !empty($cfg['db_host']) && !empty($cfg['db_name']) && isset($cfg['db_user']);
}

function ensureMosaicConfiguredOrRenderSetup(): bool
{
    return mosaicIsConfigured();
}

function mosaicDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $cfg = mosaicLoadLocalConfig();
    $host = (string) ($cfg['db_host'] ?? 'localhost');
    $port = (int) ($cfg['db_port'] ?? 3306);
    $name = (string) ($cfg['db_name'] ?? '');
    $user = (string) ($cfg['db_user'] ?? '');
    $pass = (string) ($cfg['db_pass'] ?? '');
    $charset = (string) ($cfg['db_charset'] ?? 'utf8mb4');

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function mosaicSyncAppVersion(PDO $db, string $version): string
{
    try {
        $stmt = $db->prepare(
            "INSERT INTO `mosaic_meta` (`meta_key`, `meta_value`)
             VALUES ('app_version', :val)
             ON DUPLICATE KEY UPDATE `meta_value` = VALUES(`meta_value`)"
        );
        $stmt->execute([':val' => json_encode(['version' => $version], JSON_UNESCAPED_UNICODE)]);
    } catch (Throwable $e) {
        // Ignorieren, falls Tabelle noch nicht existiert
    }
    return $version;
}

function mosaicGetSchemaVersion(PDO $db): string
{
    try {
        $stmt = $db->query("SELECT `meta_value` FROM `mosaic_meta` WHERE `meta_key` = 'schema_version' LIMIT 1");
        $row = $stmt->fetch();
        if ($row) {
            $decoded = json_decode((string) $row['meta_value'], true);
            if (is_array($decoded) && !empty($decoded['version'])) {
                return (string) $decoded['version'];
            }
        }
    } catch (Throwable $e) {
        // Fallback
    }
    return MOSAIC_SCHEMA_VERSION;
}

function mosaicGetDataFingerprint(PDO $db): string
{
    try {
        $metaRows = $db->query("SELECT `meta_key`, `meta_value` FROM `mosaic_meta` ORDER BY `meta_key` ASC")->fetchAll();
        $slidesRows = $db->query("SELECT * FROM `mosaic_slides` ORDER BY `id` ASC")->fetchAll();
        $eventsRows = $db->query("SELECT * FROM `mosaic_events` ORDER BY `id` ASC")->fetchAll();

        $raw = json_encode([
            'meta' => $metaRows,
            'slides' => $slidesRows,
            'events' => $eventsRows,
        ], JSON_UNESCAPED_UNICODE);

        return hash('sha256', (string) $raw);
    } catch (Throwable $e) {
        return hash('sha256', microtime(true) . random_bytes(8));
    }
}

function mosaicWriteAuditLog(
    PDO $db,
    array $user,
    string $action,
    string $entityType,
    string $entityId,
    string $summary = ''
): void {
    try {
        $stmt = $db->prepare(
            "INSERT INTO `mosaic_audit_log`
             (`actor_id`, `actor_name`, `action`, `entity_type`, `entity_id`, `summary`, `created_at`)
             VALUES (:actor_id, :actor_name, :action, :entity_type, :entity_id, :summary, :created_at)"
        );
        $stmt->execute([
            ':actor_id' => (string) ($user['id'] ?? 'system'),
            ':actor_name' => (string) ($user['name'] ?? $user['username'] ?? 'Admin'),
            ':action' => $action,
            ':entity_type' => $entityType,
            ':entity_id' => $entityId,
            ':summary' => $summary,
            ':created_at' => date('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $e) {
        // Audit-Log darf Hauptaktion nicht blockieren
    }
}

function mosaicRenderAutoSyncScript(string $pollUrl = 'api_sync.php', int $intervalMs = 5000, bool $autoReload = true): string
{
    $verEsc = htmlspecialchars(MOSAIC_APP_VERSION, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $urlJson = json_encode($pollUrl, JSON_UNESCAPED_SLASHES | ENT_HEX_TAG);
    $ms = max(2000, min(120000, $intervalMs));
    $reloadBool = $autoReload ? 'true' : 'false';

    return <<<HTML
<script>
(function () {
  const POLL_URL = {$urlJson};
  const INTERVAL_MS = {$ms};
  const AUTO_RELOAD = {$reloadBool};
  const CLIENT_VERSION = "{$verEsc}";
  let lastFingerprint = null;
  let syncing = false;

  async function checkUpdates(forceReloadIfChanged) {
    if (syncing || document.hidden) return;
    syncing = true;
    try {
      const sep = POLL_URL.includes('?') ? '&' : '?';
      const res = await fetch(POLL_URL + sep + '_t=' + Date.now(), {
        cache: 'no-store',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      });
      if (!res.ok) return;
      const data = await res.json();
      if (!data || !data.ok) return;

      const fp = String(data.fingerprint || '');
      const srvVer = String(data.app_version || CLIENT_VERSION);

      if (lastFingerprint === null) {
        lastFingerprint = fp;
        window.dispatchEvent(new CustomEvent('mosaic:data-updated', { detail: data, initial: true }));
        return;
      }

      if (fp !== lastFingerprint || srvVer !== CLIENT_VERSION) {
        lastFingerprint = fp;
        window.dispatchEvent(new CustomEvent('mosaic:data-updated', { detail: data, initial: false }));
        if (AUTO_RELOAD || forceReloadIfChanged) {
          window.location.reload();
        }
      }
    } catch (err) {
      // Stiller Fallback bei Netzwerkunterbrechung
    } finally {
      syncing = false;
    }
  }

  checkUpdates(false);
  setInterval(function () {
    checkUpdates(false);
  }, INTERVAL_MS);

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) {
      checkUpdates(false);
    }
  });
})();
</script>
HTML;
}