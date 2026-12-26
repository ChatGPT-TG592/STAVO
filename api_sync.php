<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!ensureMosaicConfiguredOrRenderSetup()) {
    echo json_encode(['ok' => false, 'setup_required' => true, 'app_version' => MOSAIC_APP_VERSION], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $db = mosaicDb();
    $appVer = mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);
    $schemaVer = mosaicGetSchemaVersion($db);
    $fingerprint = mosaicGetDataFingerprint($db);

    $dispStmt = $db->prepare("SELECT `meta_value` FROM `mosaic_meta` WHERE `meta_key` = 'display_config' LIMIT 1");
    $dispStmt->execute();
    $rawDisp = $dispStmt->fetchColumn();
    $displayConfig = [];
    if (is_string($rawDisp) && trim($rawDisp) !== '') {
        $decodedDisp = json_decode($rawDisp, true);
        if (is_array($decodedDisp)) {
            $displayConfig = $decodedDisp;
        }
    }

    echo json_encode([
        'ok' => true,
        'app_version' => $appVer,
        'schema_version' => $schemaVer,
        'fingerprint' => $fingerprint,
        'server_time' => date('c'),
        'display_config' => $displayConfig,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('Mosaic api_sync error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'app_version' => MOSAIC_APP_VERSION,
        'error' => 'Interner Fehler bei der Synchronisation.',
    ], JSON_UNESCAPED_UNICODE);
}