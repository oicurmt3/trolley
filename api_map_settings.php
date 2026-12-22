<?php
/**
 * api_map_settings.php -- public map display settings for WA Trolley Report
 *
 * GET returns JSON:
 *   { "greyMarkerAgeDays": 0 }
 *
 * 0 means report markers always use the normal pin.
 * A positive value shows reports that old, or older, as a red dot.
 */

declare(strict_types=1);

if (function_exists('header_remove')) {
    header_remove('X-Powered-By');
}
header('Content-Type: application/json');
header('Cache-Control: no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/includes/app_config.php';
applyConfiguredCors(['GET', 'OPTIONS'], ['Content-Type'], false);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'GET only']);
    exit;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/includes/site_settings.php';

$db = getDatabase();
if ($db === null) {
    http_response_code(500);
    echo json_encode(['error' => 'Database unavailable']);
    exit;
}

echo json_encode([
    'greyMarkerAgeDays' => get_grey_marker_age_days($db),
]);
