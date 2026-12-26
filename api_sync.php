<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!ensureMosaicConfiguredOrRenderSetup()) {
    echo json_encode(['ok' => false, 'setup_required' => true, 'app_version' => MOSAIC_APP_VERSION]);
    exit;
}

function mosaicNormalizeAnnouncementsList(array $metaMap): array
{
    $list = [];
    if (isset($metaMap['announcements']) && is_array($metaMap['announcements'])) {
        $items = $metaMap['announcements']['items'] ?? $metaMap['announcements'];
        if (is_array($items)) {
            foreach ($items as $idx => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $title = trim((string) ($row['title'] ?? ''));
                $text = trim((string) ($row['text'] ?? ''));
                if ($title === '' && $text === '') {
                    continue;
                }
                $lvl = in_array((string) ($row['level'] ?? 'info'), ['info', 'warning', 'urgent'], true)
                    ? (string) $row['level']
                    : 'info';
                $list[] = [
                    'id' => (string) ($row['id'] ?? ('ann_' . ($idx + 1))),
                    'enabled' => !empty($row['enabled']),
                    'level' => $lvl,
                    'title' => $title,
                    'text' => $text,
                    'cta_label' => trim((string) ($row['cta_label'] ?? '')),
                    'cta_url' => trim((string) ($row['cta_url'] ?? '')),
                ];
            }
        }
    }

    if (empty($list) && isset($metaMap['announcement']) && is_array($metaMap['announcement'])) {
        $a = $metaMap['announcement'];
        $title = trim((string) ($a['title'] ?? ''));
        $text = trim((string) ($a['text'] ?? ''));
        if ($title !== '' || $text !== '') {
            $lvl = in_array((string) ($a['level'] ?? 'info'), ['info', 'warning', 'urgent'], true)
                ? (string) $a['level']
                : 'info';
            $list[] = [
                'id' => 'ann_legacy',
                'enabled' => !empty($a['enabled']),
                'level' => $lvl,
                'title' => $title,
                'text' => $text,
                'cta_label' => trim((string) ($a['cta_label'] ?? '')),
                'cta_url' => trim((string) ($a['cta_url'] ?? '')),
            ];
        }
    }

    return $list;
}

try {
    $db = mosaicDb();
    $appVer = mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);
    $schemaVer = mosaicGetSchemaVersion($db);
    $fingerprint = mosaicGetDataFingerprint($db);

    $metaRows = $db->query("SELECT `meta_key`, `meta_value` FROM `mosaic_meta`")->fetchAll();
    $metaMap = [];
    foreach ($metaRows as $r) {
        $decoded = json_decode((string) $r['meta_value'], true);
        $metaMap[(string) $r['meta_key']] = is_array($decoded) ? $decoded : [];
    }

    $displayConfig = array_merge([
        'layout' => 'split',
        'audience' => 'all',
        'auto_rotate' => true,
        'ticker_enabled' => true,
        'ticker_speed' => 24,
    ], $metaMap['display_config'] ?? []);

    $allAnnouncements = mosaicNormalizeAnnouncementsList($metaMap);
    $activeAnnouncements = array_values(array_filter(
        $allAnnouncements,
        static fn(array $a): bool => !empty($a['enabled'])
    ));

    $audience = in_array(strtolower((string) ($displayConfig['audience'] ?? 'all')), ['all', 'public', 'teachers'], true)
        ? strtolower((string) $displayConfig['audience'])
        : 'all';

    $sql = "SELECT `id`, `title`, `badge`, `body`, `image_url`, `duration_sec`, `audience`
            FROM `mosaic_slides` WHERE `visible` = 1";
    if ($audience === 'public') {
        $sql .= " AND `audience` IN ('both', 'public')";
    } elseif ($audience === 'teachers') {
        $sql .= " AND `audience` IN ('both', 'teachers')";
    }
    $sql .= " ORDER BY `sort_order` ASC, `id` ASC";
    $slides = $db->query($sql)->fetchAll();

    $evStmt = $db->prepare(
        "SELECT `id`, `title`, `event_date`, `start_time`, `end_time`, `location`, `category`
         FROM `mosaic_events`
         WHERE `event_date` >= :today
         ORDER BY `event_date` ASC, `start_time` ASC
         LIMIT 8"
    );
    $evStmt->execute([':today' => date('Y-m-d')]);
    $upcomingEvents = $evStmt->fetchAll();

    echo json_encode([
        'ok' => true,
        'app_version' => $appVer,
        'schema_version' => $schemaVer,
        'fingerprint' => $fingerprint,
        'server_time' => date('c'),
        'display_config' => $displayConfig,
        'announcements' => $activeAnnouncements,
        'slides' => $slides,
        'upcoming_events' => $upcomingEvents,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'app_version' => MOSAIC_APP_VERSION,
        'error' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}