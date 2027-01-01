<?php
/**
 * admin.php -- WA Trolley Report Admin Panel
 *
 * Password-protected admin interface for:
 * - Viewing submission statistics (reports per day, top brands, top suburbs)
 * - Deleting individual log entries (spam/test removal)
 * - Viewing and managing brand contact details
 * - Viewing LGA contact details
 * - Viewing recent error log entries
 *
 * Authentication: simple password hash check (no database required).
 * Change the password hash below after first deployment.
 *
 * Version: 1.4
 */

// Secure session configuration
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_secure', 1);
ini_set('session.cookie_samesite', 'Strict');
ini_set('session.use_strict_mode', 1);

session_start();

if (function_exists('header_remove')) {
    header_remove('X-Powered-By');
}

require_once __DIR__ . '/includes/app_config.php';
require_once __DIR__ . '/includes/data_files.php';
require_once __DIR__ . '/includes/admin_security.php';
require_once __DIR__ . '/includes/asset_version.php';
$adminCsrfToken = admin_ensure_csrf_token();

// =============================================================================
// CONFIGURATION
// =============================================================================

// File paths
$logDirectory = __DIR__;

$appConfig = loadAppConfig();
$adminPasswordHash = (string) ($appConfig['admin_password_hash'] ?? '');
$adminConfigMissing = ($adminPasswordHash === '');
$brandContactsFilePath = $logDirectory . '/brand_contacts.json';
$brandContactsExamplePath = $logDirectory . '/brand_contacts.example.json';
$lgaContactsFilePath = $logDirectory . '/lga_contact_details.json';
$errorLogFilePath = $logDirectory . '/error_log';
$rateLimitFilePath = $logDirectory . '/rate_limits.json';

// =============================================================================
// AUTHENTICATION
// =============================================================================

$loginError = '';
$isAuthenticated = isset($_SESSION['admin_authenticated']) && $_SESSION['admin_authenticated'] === true;

// Verify session is bound to the same user-agent (prevents session hijacking)
if ($isAuthenticated && isset($_SESSION['admin_user_agent'])) {
    if ($_SESSION['admin_user_agent'] !== ($_SERVER['HTTP_USER_AGENT'] ?? '')) {
        session_destroy();
        session_start();
        $isAuthenticated = false;
    }
}

// Handle login
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_password']) && !$isAuthenticated) {
    $throttle = admin_login_throttle_status();
    if ($throttle['locked']) {
        $mins = (int)ceil(($throttle['retry_after'] ?? ADMIN_LOGIN_LOCKOUT_SECONDS) / 60);
        $loginError = 'Too many failed login attempts. Try again in about ' . $mins . ' minute(s).';
    } elseif (!admin_validate_csrf($_POST['admin_csrf'] ?? null)) {
        $loginError = 'Invalid security token. Please reload this page and try again.';
    } elseif ($adminConfigMissing) {
        $loginError = 'Admin is not configured. Create config.local.php on the server (see config.local.example.php and DEPLOYMENT.md).';
    } elseif (password_verify($_POST['admin_password'], $adminPasswordHash)) {
        admin_login_clear_failures();
        session_regenerate_id(true);
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['admin_login_time'] = time();
        $_SESSION['admin_user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
        $adminCsrfToken = $_SESSION['admin_csrf_token'];
        $isAuthenticated = true;
    } else {
        admin_login_record_failure();
        $loginError = 'Invalid password.';
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        error_log("PHP Security: Failed admin login attempt from IP $ip at " . gmdate('Y-m-d H:i:s') . " UTC");
    }
}

// Handle logout
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    session_destroy();
    header('Location: admin.php');
    exit;
}

// Session timeout (2 hours)
if ($isAuthenticated && isset($_SESSION['admin_login_time'])) {
    if ((time() - $_SESSION['admin_login_time']) > 7200) {
        session_destroy();
        session_start();
        header('Location: admin.php');
        exit;
    }
}

// =============================================================================
// API ACTIONS (authenticated only, JSON responses)
// =============================================================================

if ($isAuthenticated && isset($_GET['action'])) {

    // --- Delete a log entry ---
    if ($_GET['action'] === 'delete') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) {
            echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']);
            exit;
        }

        $input = admin_read_json_body();
        $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid ID.']);
            exit;
        }

        if (deleteReport($db, $id)) {
            echo json_encode(['status' => 'success', 'message' => 'Entry deleted.', 'remaining' => getReportCount($db)]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Entry not found or could not be deleted.']);
        }
        exit;
    }

    // --- Get stats (JSON) ---
    if (!function_exists('admin_report_day_perth')) {
        /**
         * @return ?string Y-m-d in Australia/Perth
         */
        function admin_report_day_perth(string $ts): ?string
        {
            $ts = trim($ts);
            if ($ts === '') {
                return null;
            }
            try {
                $dt = new DateTime($ts, new DateTimeZone('UTC'));
            } catch (Exception $e) {
                try {
                    $dt = new DateTime($ts);
                } catch (Exception $e2) {
                    return null;
                }
            }
            $dt->setTimezone(new DateTimeZone('Australia/Perth'));
            return $dt->format('Y-m-d');
        }
    }

    if ($_GET['action'] === 'stats') {
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) {
            echo json_encode(['error' => 'Database unavailable']);
            exit;
        }

        $reports = getReports($db);
        $totalReports = count($reports);
        $brandCounts = [];
        $suburbCounts = [];
        $dailyCounts = [];
        $conditionCounts = [];

        foreach ($reports as $log) {
            if (isset($log['brands']) && is_array($log['brands'])) {
                foreach ($log['brands'] as $brand) {
                    $brandCounts[$brand] = ($brandCounts[$brand] ?? 0) + 1;
                }
            }
            $suburb = $log['suburb'] ?? 'Unknown';
            $suburbCounts[$suburb] = ($suburbCounts[$suburb] ?? 0) + 1;
            $ts = $log['serverTimestampUTC'] ?? $log['timestamp'] ?? '';
            $date = admin_report_day_perth((string) $ts);
            if ($date) {
                $dailyCounts[$date] = ($dailyCounts[$date] ?? 0) + 1;
            }
            if (isset($log['conditions']) && is_array($log['conditions'])) {
                foreach ($log['conditions'] as $brand => $conditions) {
                    if (is_array($conditions)) {
                        foreach ($conditions as $cond) {
                            $conditionCounts[$cond] = ($conditionCounts[$cond] ?? 0) + 1;
                        }
                    }
                }
            }
        }

        arsort($brandCounts);
        arsort($suburbCounts);
        arsort($conditionCounts);
        ksort($dailyCounts);

        require_once __DIR__ . '/includes/brand_store_stats.php';
        $brandStoreStats = brand_store_stats_from_reports($reports);

        $perthTz = new DateTimeZone('Australia/Perth');
        $endPerth = new DateTime('now', $perthTz);
        $todayPerth = $endPerth->format('Y-m-d');
        $last30Days = [];
        for ($i = 29; $i >= 0; $i--) {
            $day = clone $endPerth;
            $day->modify('-' . $i . ' days');
            $key = $day->format('Y-m-d');
            $label = $day->format('d/m');
            $last30Days[$label] = $dailyCounts[$key] ?? 0;
        }

        echo json_encode([
            'totalReports' => $totalReports,
            'brandCounts' => $brandCounts,
            'suburbCounts' => array_slice($suburbCounts, 0, 20, true),
            'dailyCounts' => $dailyCounts,
            'last30Days' => $last30Days,
            'todayPerth' => $todayPerth,
            'conditionCounts' => $conditionCounts,
            'brandStoreStats' => $brandStoreStats['brands'],
            'overallNearestStoreAvgKm' => $brandStoreStats['overallAvgDistanceKm'],
            'overallNearestStoreCount' => $brandStoreStats['overallCount'],
            'overallNearestStoreRereportCount' => $brandStoreStats['overallRereportCount']
        ]);
        exit;
    }

    // --- Create brand account ---
    if ($_GET['action'] === 'create_brand') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) { echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']); exit; }

        $input = admin_read_json_body();
        $brandName = trim(strip_tags((string) ($input['brand_name'] ?? '')));
        if (empty($brandName)) { echo json_encode(['status' => 'error', 'message' => 'Brand name required.']); exit; }

        $result = createBrandAccount($db, $brandName);
        if ($result) {
            echo json_encode(['status' => 'success', 'message' => 'Brand account created.', 'account' => $result]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to create account. Brand may already exist.']);
        }
        exit;
    }

    // --- Toggle brand account active/inactive ---
    if ($_GET['action'] === 'toggle_brand') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) { echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']); exit; }

        $input = admin_read_json_body();
        $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        $active = ((string) ($input['active'] ?? '0')) === '1';
        if ($id && toggleBrandAccount($db, $id, $active)) {
            echo json_encode(['status' => 'success', 'message' => $active ? 'Account activated.' : 'Account suspended.']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to update account.']);
        }
        exit;
    }

    // --- Delete brand account ---
    if ($_GET['action'] === 'delete_brand') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) { echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']); exit; }

        $input = admin_read_json_body();
        $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        if ($id && deleteBrandAccount($db, $id)) {
            echo json_encode(['status' => 'success', 'message' => 'Brand account deleted.']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to delete account.']);
        }
        exit;
    }

    // --- Regenerate brand token ---
    if ($_GET['action'] === 'regen_token') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) { echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']); exit; }

        $input = admin_read_json_body();
        $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        $newToken = $id ? regenerateBrandToken($db, $id) : false;
        if ($newToken) {
            echo json_encode(['status' => 'success', 'message' => 'Token regenerated.', 'token' => $newToken]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to regenerate token.']);
        }
        exit;
    }

    // --- Regenerate ALL brand tokens (excludes ADMIN_INTERNAL) ---
    if ($_GET['action'] === 'regen_all_tokens') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) {
            echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']);
            exit;
        }
        require_once __DIR__ . '/includes/brand_token_rotation.php';
        try {
            $result = regenerateAllBrandTokens($db);
        } catch (Throwable $e) {
            error_log('PHP Error: brand token regeneration failed.');
            echo json_encode(['status' => 'error', 'message' => 'Failed to regenerate tokens.']);
            exit;
        }
        $summary = brand_rotation_skip_summary($result['skip_reasons']);
        if ($result['errors'] !== [] && $result['updated'] === 0) {
            echo json_encode(['status' => 'error', 'message' => 'Failed to regenerate tokens.', 'errors' => $result['errors']]);
        } elseif ($result['updated'] < 1) {
            $message = 'No brand portal tokens were regenerated.';
            if ($summary !== '') {
                $message .= ' Skipped ' . $result['skipped'] . ' (' . $summary . ').';
            }
            echo json_encode(['status' => 'error', 'message' => $message, 'skipped' => $result['skipped']]);
        } else {
            $message = 'Rotated ' . $result['updated'] . ', skipped ' . $result['skipped'];
            if ($summary !== '') {
                $message .= ' (' . $summary . ')';
            }
            $message .= '. Copy the new portal links from the table and send them to each brand.';
            echo json_encode([
                'status' => 'success',
                'message' => $message,
                'count' => $result['updated'],
                'skipped' => $result['skipped'],
                'skip_reasons' => $result['skip_reasons'],
            ]);
        }
        exit;
    }

    // --- Apply tokens from brand_tokens.local.json on server (no tokens in response) ---
    if ($_GET['action'] === 'apply_brand_tokens_local') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/includes/brand_token_rotation.php';
        $db = getDatabase();
        if ($db === null) {
            echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']);
            exit;
        }
        $uploaded = loadBrandTokensUploadedFile('token_file');
        if ($uploaded === false) {
            echo json_encode([
                'status' => 'error',
                'message' => 'The uploaded token file was rejected. Use a JSON file under 64 KB with an accounts list.',
            ]);
            exit;
        }
        $fileData = $uploaded;
        if ($fileData === null) {
            $localPath = __DIR__ . '/brand_tokens.local.json';
            $fileData = loadBrandTokensLocalFile($localPath);
        }
        if ($fileData === null) {
            echo json_encode([
                'status' => 'error',
                'message' => 'No token file to apply. Choose brand_tokens.local.json below, or place that file in the trolley folder on the server.',
            ]);
            exit;
        }
        try {
            $result = rotateBrandPortalTokensFromFile($db, $fileData);
        } catch (Throwable $e) {
            error_log('PHP Error: applying brand token file failed.');
            echo json_encode(['status' => 'error', 'message' => 'Failed to apply tokens.']);
            exit;
        }
        if ($result['updated'] < 1) {
            $summary = brand_rotation_skip_summary($result['skip_reasons']);
            $message = 'No tokens applied.';
            if ($summary !== '') {
                $message .= ' Skipped ' . $result['skipped'] . ' (' . $summary . ').';
            }
            echo json_encode(['status' => 'error', 'message' => $message, 'errors' => $result['errors']]);
        } else {
            echo json_encode([
                'status' => 'success',
                'message' => 'Applied tokens for ' . $result['updated'] . ' account(s). Skipped ' . $result['skipped'] . '. Copy the portal links from the table.',
                'count' => $result['updated'],
                'skipped' => $result['skipped'],
            ]);
        }
        exit;
    }

    // --- Email a brand its portal link ---
    if ($_GET['action'] === 'email_portal_link') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/includes/portal_mail.php';
        $db = getDatabase();
        if ($db === null) {
            echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']);
            exit;
        }

        $input = admin_read_json_body();
        $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid account.']);
            exit;
        }

        $stmt = $db->prepare('SELECT id, brand_name, token, is_active FROM brand_accounts WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $account = $stmt->fetch();
        if (!$account) {
            echo json_encode(['status' => 'error', 'message' => 'Brand account not found.']);
            exit;
        }
        if (brandAccountIsInternal($account)) {
            echo json_encode(['status' => 'error', 'message' => 'The internal admin account has no portal email.']);
            exit;
        }
        if ((int) $account['is_active'] !== 1) {
            echo json_encode(['status' => 'error', 'message' => 'Activate this account before emailing its portal link.']);
            exit;
        }
        $token = (string) $account['token'];
        if (strlen($token) !== 64 || !ctype_xdigit($token)) {
            echo json_encode(['status' => 'error', 'message' => 'This account does not have a usable portal link.']);
            exit;
        }

        ensure_brand_contacts_file($brandContactsFilePath, $brandContactsExamplePath);
        $contacts = read_json_file($brandContactsFilePath);
        if ($contacts === null) {
            echo json_encode(['status' => 'error', 'message' => 'Brand contact emails could not be read.']);
            exit;
        }
        $recipients = portal_mail_recipients_for_account((string) $account['brand_name'], $contacts);
        if ($recipients === []) {
            echo json_encode(['status' => 'error', 'message' => 'No valid email is saved for this brand. Add one on the Brand Contacts tab.']);
            exit;
        }

        $throttle = portal_mail_throttle_check();
        if (!$throttle['allowed']) {
            $mins = (int) ceil(($throttle['retry_after'] ?? PORTAL_MAIL_WINDOW_SECONDS) / 60);
            echo json_encode(['status' => 'error', 'message' => 'Too many portal emails. Try again in about ' . $mins . ' minute(s).']);
            exit;
        }

        $brandName = (string) $account['brand_name'];
        $portalUrl = portal_mail_portal_url($token);
        $sent = portal_mail_send(
            $recipients,
            portal_mail_subject($brandName),
            portal_mail_body($brandName, $portalUrl)
        );
        if (!$sent) {
            error_log('PHP Error: portal link email failed for account id ' . (int) $account['id']);
            echo json_encode(['status' => 'error', 'message' => 'The server could not send the email from ' . portal_mail_from_address() . '.']);
            exit;
        }

        echo json_encode([
            'status' => 'success',
            'message' => 'Portal email sent to ' . implode(', ', $recipients) . '.',
            'recipients' => $recipients,
        ]);
        exit;
    }

    // --- Get brand accounts list ---
    if ($_GET['action'] === 'brand_accounts') {
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) { echo json_encode([]); exit; }
        echo json_encode(getAllBrandAccounts($db));
        exit;
    }

    // --- Get collection stats ---
    if ($_GET['action'] === 'collection_stats') {
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) { echo json_encode(['error' => 'Database unavailable']); exit; }

        $stats = getCollectionStats($db);

        // Per-brand stats
        $accounts = getAllBrandAccounts($db);
        $brandStats = [];
        foreach ($accounts as $acc) {
            $bs = getCollectionStats($db, (int)$acc['id']);
            $bs['brandName'] = $acc['brand_name'];
            $brandStats[] = $bs;
        }
        $stats['perBrand'] = $brandStats;

        echo json_encode($stats);
        exit;
    }

    // --- Reverse a collection (via API, uses reportId) ---
    if ($_GET['action'] === 'reverse_collection') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) { echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']); exit; }

        $input = admin_read_json_body();
        $reportId = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        $notes = trim(strip_tags((string) ($input['notes'] ?? 'Reversed by admin')));
        if ($reportId && reverseCollection($db, $reportId, $notes)) {
            echo json_encode(['status' => 'success', 'message' => 'Collection reversed for report #' . $reportId]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'No active collection found for this report.']);
        }
        exit;
    }

    // --- Admin: mark a report as collected (creates collection without brand account) ---
    if ($_GET['action'] === 'mark_collected') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        $db = getDatabase();
        if ($db === null) { echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']); exit; }

        $input = admin_read_json_body();
        $reportId = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        if (!$reportId || $reportId < 1) { echo json_encode(['status' => 'error', 'message' => 'Invalid ID.']); exit; }

        // Check for an existing active collection whose brand account may have been deleted
        $stmt = $db->prepare("
            SELECT c.id, ba.id AS ba_id
            FROM collections c
            LEFT JOIN brand_accounts ba ON c.brand_account_id = ba.id
            WHERE c.report_id = :rid AND c.reversed_by_admin = 0
            ORDER BY c.id DESC LIMIT 1
        ");
        $stmt->execute([':rid' => $reportId]);
        $existing = $stmt->fetch();

        // If an orphaned collection exists (brand account deleted), reverse it first
        if ($existing && $existing['ba_id'] === null) {
            reverseCollection($db, $reportId, 'Auto-reversed: orphaned collection (brand account deleted)');
        }

        // Find or create an "Admin" brand account to attribute the collection to
        $adminAccount = getBrandAccountByToken($db, 'ADMIN_INTERNAL');
        if (!$adminAccount) {
            try {
                $db->exec("INSERT OR IGNORE INTO brand_accounts (brand_name, token, is_active) VALUES ('Admin', 'ADMIN_INTERNAL', 1)");
                $adminAccount = getBrandAccountByToken($db, 'ADMIN_INTERNAL');
            } catch (PDOException $e) {
                echo json_encode(['status' => 'error', 'message' => 'Could not create admin account: ' . $e->getMessage()]);
                exit;
            }
        }

        if (!$adminAccount) {
            echo json_encode(['status' => 'error', 'message' => 'Admin account could not be found or created.']);
            exit;
        }

        // Verify both the report and the admin account exist before attempting collection
        $verifyReport = $db->prepare("SELECT id FROM reports WHERE id = :id");
        $verifyReport->execute([':id' => $reportId]);
        if (!$verifyReport->fetch()) {
            echo json_encode(['status' => 'error', 'message' => 'Report #' . $reportId . ' not found in database.']);
            exit;
        }

        $verifyAccount = $db->prepare("SELECT id FROM brand_accounts WHERE id = :id");
        $verifyAccount->execute([':id' => (int)$adminAccount['id']]);
        if (!$verifyAccount->fetch()) {
            echo json_encode(['status' => 'error', 'message' => 'Admin account ID ' . $adminAccount['id'] . ' missing from brand_accounts table.']);
            exit;
        }

        $result = recordCollection($db, $reportId, (int)$adminAccount['id']);
        if (is_int($result)) {
            echo json_encode(['status' => 'success', 'message' => 'Report #' . $reportId . ' marked as collected by admin.']);
        } elseif (is_array($result)) {
            echo json_encode(['status' => 'error', 'message' => 'Collection failed: ' . $result['message']]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Unknown error recording collection.']);
        }
        exit;
    }

    // --- Save brand contacts ---
    if ($_GET['action'] === 'save_brand_contacts') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        ensure_brand_contacts_file($brandContactsFilePath, $brandContactsExamplePath);
        $input = admin_read_json_body();
        if (!is_array($input)) { echo json_encode(['status' => 'error', 'message' => 'Invalid data']); exit; }

        // Sanitise each entry
        $clean = [];
        foreach ($input as $brand => $details) {
            $b = trim(strip_tags($brand));
            if (empty($b)) continue;
            $email = sanitize_brand_contact_emails((string)($details['email'] ?? ''));
            if ($email === null) {
                echo json_encode([
                    'status' => 'error',
                    'message' => 'Invalid email for ' . $b . '. Separate multiple addresses with ;'
                ]);
                exit;
            }
            $clean[$b] = [
                'email' => $email,
                'phone' => trim(strip_tags($details['phone'] ?? ''))
            ];
        }

        if (file_put_contents($brandContactsFilePath, json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) !== false) {
            echo json_encode(['status' => 'success', 'message' => 'Brand contacts saved.']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Could not write file.']);
        }
        exit;
    }

    // --- Map marker age setting ---
    if ($_GET['action'] === 'map_settings') {
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/includes/site_settings.php';
        $db = getDatabase();
        if ($db === null) {
            echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']);
            exit;
        }
        echo json_encode([
            'status' => 'success',
            'greyMarkerAgeDays' => get_grey_marker_age_days($db),
            'recentReportAgeDays' => get_recent_report_age_days($db),
        ]);
        exit;
    }

    if ($_GET['action'] === 'save_map_settings') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/includes/site_settings.php';
        $db = getDatabase();
        if ($db === null) {
            echo json_encode(['status' => 'error', 'message' => 'Database unavailable.']);
            exit;
        }
        $input = admin_read_json_body();
        $days = normalize_grey_marker_age_days($input['greyMarkerAgeDays'] ?? null);
        if ($days === null) {
            echo json_encode(['status' => 'error', 'message' => 'Enter a whole number of days from 0 to 3650.']);
            exit;
        }
        if (!set_grey_marker_age_days($db, $days)) {
            echo json_encode(['status' => 'error', 'message' => 'Could not save the map setting.']);
            exit;
        }
        $recentDays = get_recent_report_age_days($db);
        if (array_key_exists('recentReportAgeDays', $input)) {
            $recentDays = normalize_recent_report_age_days($input['recentReportAgeDays']);
            if ($recentDays === null) {
                echo json_encode(['status' => 'error', 'message' => 'Enter a whole number of days from 0 to 365 for recent trolleys.']);
                exit;
            }
            if (!set_recent_report_age_days($db, $recentDays)) {
                echo json_encode(['status' => 'error', 'message' => 'Could not save the recent trolley setting.']);
                exit;
            }
        }
        $greyMessage = $days === 0
            ? 'Normal markers will be used for every report.'
            : 'Reports ' . $days . ' day' . ($days === 1 ? '' : 's') . ' old or more will show as a red dot.';
        $recentMessage = $recentDays === 0
            ? ' Recent trolleys are hidden on the home map.'
            : ' Home map shows trolleys reported in the last ' . $recentDays . ' day' . ($recentDays === 1 ? '' : 's') . '.';
        echo json_encode([
            'status' => 'success',
            'message' => $greyMessage . $recentMessage,
            'greyMarkerAgeDays' => $days,
            'recentReportAgeDays' => $recentDays,
        ]);
        exit;
    }

    // --- Save LGA contacts ---
    if ($_GET['action'] === 'save_lga_contacts') {
        admin_require_post();
        admin_api_require_csrf();
        header('Content-Type: application/json');
        $input = admin_read_json_body();
        if (!is_array($input)) { echo json_encode(['status' => 'error', 'message' => 'Invalid data']); exit; }

        // Sanitise
        $clean = [];
        foreach ($input as $entry) {
            $name = trim(strip_tags($entry['LGAFullName'] ?? ''));
            $email = filter_var($entry['email'] ?? '', FILTER_SANITIZE_EMAIL);
            if (empty($name)) continue;
            $clean[] = ['LGAFullName' => $name, 'email' => $email];
        }

        if (file_put_contents($lgaContactsFilePath, json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) !== false) {
            echo json_encode(['status' => 'success', 'message' => 'LGA contacts saved.']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Could not write file.']);
        }
        exit;
    }
}

// =============================================================================
// HTML OUTPUT
// =============================================================================
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Admin - WA Trolley Report</title>
    <link rel="icon" href="<?php echo trolley_asset_href('favicon.svg'); ?>" type="image/svg+xml">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
     integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY="
     crossorigin=""/>
    <link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.css"
     integrity="sha256-+bdWuWOXMFkX0v9Cvr3OWClPiYefDQz9GGZP/7xZxdc="
     crossorigin="anonymous" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.Default.css"
     integrity="sha256-LWhzWaQGZRsWFrrJxg+6Zn8TT84k0/trtiHBc6qcGpY="
     crossorigin="anonymous" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
     integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo="
     crossorigin=""></script>
    <script src="https://unpkg.com/leaflet.markercluster@1.4.1/dist/leaflet.markercluster.js"
     integrity="sha256-WL6HHfYfbFEkZOFdsJQeY7lJG/E5airjvqbznghUzRw="
     crossorigin="anonymous"></script>
    <script src="<?php echo trolley_asset_href('map_marker_age.js'); ?>"></script>
    <script src="<?php echo trolley_asset_href('trolley_log_groups.js'); ?>"></script>
    <link rel="stylesheet" href="<?php echo trolley_asset_href('styles.css'); ?>">
    <style>
        body { padding: 10px; }
        .container { max-width: 1000px; padding: 20px; }
        h1 { font-size: 1.6em; text-align: center; margin-bottom: 15px; color: var(--highlight); }
        h2 { font-size: 1.2em; margin: 20px 0 10px 0; color: var(--text-color); border-bottom: 1px solid var(--border-color); padding-bottom: 5px; }

        /* Admin map */
        #admin-map { width: 100%; height: 350px; border-radius: 5px; border: 1px solid var(--border-color); margin-bottom: 15px; position: relative; z-index: 0; }
        .map-age-setting { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 0 0 12px 0; }
        .map-age-setting label { font-size: 0.9em; }
        .map-age-setting input[type="number"] {
            width: 5.5em; min-height: 44px; padding: 8px 10px; font-size: 1em;
            border: 1px solid var(--border-color); border-radius: 5px;
            background-color: var(--input-bg); color: var(--input-text);
        }
        .map-age-setting button {
            min-height: 44px; padding: 8px 14px; border: none; border-radius: 5px; cursor: pointer;
            background-color: var(--button-bg); color: var(--button-text); font-size: 0.95em;
        }
        .map-age-note { font-size: 0.85em; color: #aaa; margin: -4px 0 12px 0; }
        .tab-content { position: relative; isolation: isolate; }
        .marker-cluster-small { background-color: rgba(181, 226, 140, 0.6); }
        .marker-cluster-small div { background-color: rgba(110, 204, 57, 0.6); }
        .marker-cluster-medium { background-color: rgba(241, 211, 87, 0.6); }
        .marker-cluster-medium div { background-color: rgba(240, 194, 12, 0.6); }
        .marker-cluster-large { background-color: rgba(253, 156, 115, 0.6); }
        .marker-cluster-large div { background-color: rgba(241, 128, 23, 0.6); }
        .marker-cluster div { width: 30px; height: 30px; margin-left: 5px; margin-top: 5px; text-align: center; border-radius: 15px; font: 12px "Helvetica Neue", Arial, Helvetica, sans-serif; color: #fff; line-height: 30px; text-shadow: 1px 1px 1px #000; }
        .marker-cluster { border-radius: 50%; box-shadow: 0 0 5px rgba(0,0,0,0.5); }

        /* Login form */
        .login-form { max-width: 300px; margin: 50px auto; text-align: center; }
        .login-form input[type="password"] {
            width: 100%; padding: 12px; margin-bottom: 10px;
            border: 1px solid var(--border-color); border-radius: 5px;
            background-color: var(--input-bg); color: var(--input-text); font-size: 1em;
        }
        .login-error { color: var(--error-color); margin-bottom: 10px; }

        /* Tabs */
        .tab-bar { display: flex; gap: 5px; margin-bottom: 15px; flex-wrap: wrap; }
        .tab-btn {
            padding: 8px 16px; border: none; border-radius: 5px 5px 0 0;
            cursor: pointer; font-size: 0.9em;
            background-color: var(--button-secondary-bg); color: var(--button-text);
            transition: background-color 0.2s;
        }
        .tab-btn:hover { background-color: var(--button-secondary-hover-bg); }
        .tab-btn.active { background-color: var(--button-bg); font-weight: bold; }
        .tab-content { display: none; }
        .tab-content.active { display: block; }

        /* Stats */
        .stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 15px; }
        .stat-card { background-color: var(--input-bg); padding: 15px; border-radius: 5px; text-align: center; border: 1px solid var(--border-color); }
        .stat-card .stat-value { font-size: 2em; font-weight: bold; color: var(--highlight); }
        .stat-card .stat-label { font-size: 0.85em; color: #aaa; }

        /* Tables */
        table { width: 100%; border-collapse: collapse; margin-bottom: 15px; font-size: 0.9em; }
        th, td { padding: 8px 10px; text-align: left; border-bottom: 1px solid var(--border-color); }
        th { background-color: #444; color: var(--highlight); position: sticky; top: 0; font-size: 0.85em; }
        td { background-color: var(--card-bg); vertical-align: middle; }
        .delete-btn {
            padding: 4px 10px; font-size: 0.8em;
            background-color: var(--error-color); color: white;
            border: none; border-radius: 3px; cursor: pointer;
        }
        .delete-btn:hover { background-color: #a71d2a; }

        /* Log viewer */
        .log-table-container { border: 1px solid var(--border-color); border-radius: 5px; }

        /* Error log */
        .error-log-pre {
            background-color: var(--input-bg); padding: 10px; border-radius: 5px;
            font-family: monospace; font-size: 0.8em; white-space: pre-wrap; word-wrap: break-word;
            max-height: 400px; overflow-y: auto; border: 1px solid var(--border-color);
        }

        /* Toolbar */
        .toolbar { display: flex; gap: 8px; margin-bottom: 10px; align-items: center; flex-wrap: wrap; }
        .toolbar a, .toolbar button {
            padding: 6px 12px; font-size: 0.85em; border-radius: 4px;
            text-decoration: none; display: inline-block;
        }
        .nav-link { background-color: var(--button-bg); color: var(--button-text); }
        .nav-link:hover { background-color: var(--button-hover-bg); color: var(--button-text); text-decoration: none; }

        /* Bar chart (simple CSS bars) */
        .bar-chart { margin: 10px 0; }
        .bar-row { display: flex; align-items: center; margin-bottom: 4px; }
        .bar-label { width: 100px; font-size: 0.85em; text-align: right; padding-right: 8px; flex-shrink: 0; }
        .bar-fill { height: 20px; border-radius: 3px; background-color: var(--button-bg); min-width: 2px; transition: width 0.3s; }
        .bar-value { margin-left: 6px; font-size: 0.8em; color: #aaa; }

        .store-stats-note { font-size: 0.85em; color: #aaa; margin: 0 0 12px; }
        .stat-grid.store-overall-grid { grid-template-columns: 1fr; }
        .store-brand-block { margin-bottom: 22px; }
        .store-brand-block h3 { margin: 10px 0 8px; font-size: 1em; }
        .store-stats-table { margin-bottom: 0; }
        .store-stats-table td.num, .store-stats-table th.num { text-align: right; white-space: nowrap; }
        .store-stats-table tr.store-stats-total td { font-weight: bold; }
        #tab-stats .log-table-container { min-height: min-content; }

        /* Toast notification */
        .admin-toast {
            position: fixed; bottom: 20px; left: 50%; transform: translateX(-50%);
            background-color: #28a745; color: white; padding: 8px 20px;
            border-radius: 5px; font-size: 0.85em; z-index: 9999;
            opacity: 0; transition: opacity 0.3s ease;
            pointer-events: none;
        }
        .admin-toast.show { opacity: 1; }

        /* Ensure all tab content panels stretch full width */
        .tab-content { width: 100%; }
        .tab-content .log-table-container { width: 100%; overflow-x: auto; }

        @media (max-width: 768px) {
            .nav-link, .tab-btn {
                min-height: 44px;
                padding: 10px 16px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                box-sizing: border-box;
            }
            .login-form .back-link {
                min-height: 44px;
                padding: 12px 16px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                box-sizing: border-box;
            }
            .stat-grid { grid-template-columns: repeat(2, 1fr); }
            .stat-grid.store-overall-grid { grid-template-columns: 1fr; }
            table { font-size: 0.8em; }
            th, td { padding: 6px; }
            .bar-label { width: 70px; font-size: 0.75em; }
        }
    </style>
</head>
<body>
<div class="container">
<!-- Toast notification -->
<div id="admin-toast" class="admin-toast"></div>

<?php if (!$isAuthenticated): ?>
    <!-- LOGIN FORM -->
    <h1>Admin Login</h1>
    <div class="login-form">
        <?php if ($loginError): ?>
            <p class="login-error"><?php echo htmlspecialchars($loginError); ?></p>
        <?php endif; ?>
        <form method="POST">
            <input type="hidden" name="admin_csrf" value="<?php echo htmlspecialchars($adminCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <label for="admin_password" class="visually-hidden">Admin password</label>
            <input type="password" id="admin_password" name="admin_password" placeholder="Admin password" required autofocus autocomplete="current-password">
            <button type="submit" class="primary" style="margin-top:5px;">Login</button>
        </form>
        <a href="index.html" class="back-link" style="margin-top:20px;">Back to Report</a>
    </div>

<?php else: ?>
    <!-- ADMIN PANEL -->
    <h1>Trolley Report Admin</h1>

    <?php
    // Surface database/extension problems (e.g. pdo_sqlite disabled after a
    // PHP version change) instead of silently reporting "Database unavailable".
    require_once __DIR__ . '/db.php';
    if (getDatabase() === null):
        $dbErrorReason = getDatabaseError();
    ?>
    <div class="login-error" style="border:1px solid var(--error-color); border-radius:6px; padding:10px 12px; margin-bottom:14px; background-color:#fff5f5;">
        <strong>Database unavailable.</strong>
        <?php echo htmlspecialchars($dbErrorReason ?: 'The database could not be opened.'); ?>
        <br>
        Fix: cPanel &gt; Select PHP Version &gt; Extensions &rarr; enable <code>pdo_sqlite</code> and <code>sqlite3</code>, then save.
    </div>
    <?php endif; ?>

    <?php
    $adminErrorLogText = 'No errors logged (or the server error log is not readable from here).';
    if (file_exists($errorLogFilePath) && is_readable($errorLogFilePath)) {
        $errorLines = file($errorLogFilePath, FILE_IGNORE_NEW_LINES);
        if ($errorLines !== false && count($errorLines) > 0) {
            $adminErrorLogText = implode("\n", array_slice($errorLines, -50));
        }
    }
    ?>

    <div class="toolbar">
        <a href="index.html" class="nav-link">Report</a>
        <a href="view_logs.php" class="nav-link">List</a>
        <a href="map_view.html" class="nav-link">Map</a>
        <a href="admin.php?action=logout" class="nav-link" style="background-color:var(--error-color);">Logout</a>
    </div>

    <!-- TABS -->
    <div class="tab-bar">
        <button class="tab-btn active" data-tab="stats">Stats</button>
        <button class="tab-btn" data-tab="logs">Manage Logs</button>
        <button class="tab-btn" data-tab="brand_accounts">Brand Accounts</button>
        <button class="tab-btn" data-tab="brands">Brand Contacts</button>
        <button class="tab-btn" data-tab="lga">LGA Contacts</button>
        <button class="tab-btn" data-tab="errors">Error Log</button>
    </div>

    <!-- STATS TAB -->
    <div class="tab-content active" id="tab-stats">
        <div class="stat-grid" id="stat-cards">
            <div class="stat-card"><div class="stat-value" id="stat-total">-</div><div class="stat-label">Total Reports</div></div>
            <div class="stat-card"><div class="stat-value" id="stat-brands">-</div><div class="stat-label">Brands Reported</div></div>
            <div class="stat-card"><div class="stat-value" id="stat-suburbs">-</div><div class="stat-label">Suburbs Covered</div></div>
            <div class="stat-card"><div class="stat-value" id="stat-today">-</div><div class="stat-label">Today</div></div>
        </div>
        <h2>Reports by Brand</h2>
        <div id="brand-chart" class="bar-chart"></div>
        <h2>Top 10 Suburbs</h2>
        <div id="suburb-chart" class="bar-chart"></div>
        <h2>Top Conditions</h2>
        <div id="condition-chart" class="bar-chart"></div>
        <h2>Reports per Day (last 30 days)</h2>
        <div id="daily-chart" class="bar-chart"></div>
        <h2>Closest store statistics</h2>
        <p class="store-stats-note">Each report, including re-reports, is counted against the closest listed store of that brand. Average distance is from the report pin to that store. Closest store is location context only, not proof of ownership. Other has no store list.</p>
        <div class="stat-grid store-overall-grid">
            <div class="stat-card"><div class="stat-value" id="stat-overall-store-km">-</div><div class="stat-label">Avg distance to nearest store</div></div>
        </div>
        <h3>By brand</h3>
        <div class="log-table-container">
            <table class="store-stats-table">
                <thead>
                    <tr>
                        <th>Brand</th>
                        <th class="num">Reports</th>
                        <th class="num">Re-reports</th>
                        <th class="num">Avg distance</th>
                    </tr>
                </thead>
                <tbody id="brand-store-summary-body"></tbody>
            </table>
        </div>
        <div id="brand-store-details"></div>
        <h2>Collection Statistics</h2>
        <div class="stat-grid" id="collection-stat-cards">
            <div class="stat-card"><div class="stat-value" id="stat-collections-active">-</div><div class="stat-label">Active Collections</div></div>
            <div class="stat-card"><div class="stat-value" id="stat-collections-reversed">-</div><div class="stat-label">Reversed</div></div>
            <div class="stat-card"><div class="stat-value" id="stat-collections-avg">-</div><div class="stat-label">Avg Days to Collect</div></div>
        </div>
        <h2>Per-Brand Collection Performance</h2>
        <div class="log-table-container">
            <table>
                <thead>
                    <tr><th>Brand</th><th>Collections</th><th>Reversed</th><th>Avg Days</th></tr>
                </thead>
                <tbody id="collection-stats-body"></tbody>
            </table>
        </div>
    </div>

    <!-- LOGS TAB -->
    <div class="tab-content" id="tab-logs">
        <h2>Map markers</h2>
        <form class="map-age-setting" id="map-age-form">
            <label for="grey-marker-age-days">Show a red dot when a report is this many days old</label>
            <input type="number" id="grey-marker-age-days" name="grey_marker_age_days" min="0" max="3650" step="1" value="0" inputmode="numeric">
            <label for="recent-report-age-days">Show recent trolleys on the home map for this many days</label>
            <input type="number" id="recent-report-age-days" name="recent_report_age_days" min="0" max="365" step="1" value="14" inputmode="numeric">
            <button type="submit">Save</button>
        </form>
        <p class="map-age-note">Use 0 for red dots to keep the normal marker for every report. Use 0 for recent trolleys to hide them on the home report map. The default recent period is 14 days.</p>
        <div id="admin-map" role="region" aria-label="Map of reported trolleys"></div>
        <h2>All Log Entries</h2>
        <p style="font-size:0.85em;color:#aaa;margin-bottom:10px;">Click a brand button to expand details. "Del" permanently removes an entry.</p>
        <div class="log-table-container">
            <table id="admin-logs-table">
                <thead>
                    <tr>
                        <th>Brand</th>
                        <th>Date</th>
                        <th>Location</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody id="admin-logs-body"></tbody>
            </table>
        </div>
    </div>

    <!-- BRAND ACCOUNTS TAB -->
    <div class="tab-content" id="tab-brand_accounts">
        <h2>Brand Portal Accounts</h2>
        <p style="font-size:0.85em;color:#aaa;margin-bottom:10px;">Create token-based login links for brands to mark trolleys as collected.</p>

        <!-- Create new account -->
        <div style="margin-bottom:15px; padding:10px; background-color:#333; border-radius:5px; border:1px solid var(--border-color);">
            <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <label for="new-brand-name" style="font-size:0.85em; font-weight:bold;">New Account:</label>
                <input type="text" id="new-brand-name" name="new_brand_name" autocomplete="off" placeholder="e.g. Coles 1, Woolworths Perth" style="padding:6px 10px; font-size:0.85em; border-radius:4px; border:1px solid var(--border-color); background-color:var(--input-bg); color:var(--input-text); width:200px;">
                <button type="button" id="create-brand-btn" style="padding:6px 12px; font-size:0.85em; border-radius:4px; border:none; cursor:pointer; background-color:#28a745; color:white;">Create</button>
            </div>
        </div>
        <div style="margin-bottom:15px;">
            <button type="button" id="regen-all-tokens-btn" class="destructive" style="padding:8px 14px; font-size:0.85em; border-radius:4px; border:none; cursor:pointer; background-color:var(--error-color); color:#fff;">Regenerate all brand tokens</button>
            <button type="button" id="apply-local-tokens-btn" class="secondary" style="padding:8px 14px; font-size:0.85em; border-radius:4px; border:none; cursor:pointer; margin-left:8px;">Apply brand_tokens.local.json</button>
            <div style="margin-top:8px; display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <label for="brand-tokens-file" style="font-size:0.8em; color:#aaa;">Token file</label>
                <input type="file" id="brand-tokens-file" accept=".json,application/json" style="font-size:0.8em; max-width:100%;">
            </div>
            <p style="font-size:0.8em;color:#aaa;margin-top:6px;">Rotates every portal link at once (except the internal admin account). Existing links stop working immediately. Apply uses the chosen JSON file, or <code>brand_tokens.local.json</code> already on the server. Names are matched first, so <code>Big W</code> and <code>BigW</code> are the same account.</p>
        </div>

        <div class="log-table-container">
            <table>
                <thead>
                    <tr>
                        <th>Brand</th>
                        <th>Status</th>
                        <th>Portal Link</th>
                        <th>Last Login</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody id="brand-accounts-body"></tbody>
            </table>
        </div>
    </div>

    <!-- BRANDS TAB -->
    <div class="tab-content" id="tab-brands">
        <h2>Brand Contact Details</h2>
        <p style="font-size:0.85em;color:#aaa;margin-bottom:10px;">Edit brand email and phone details below. Separate multiple email addresses with a semicolon (;). Changes auto-save on edit.</p>
        <div class="log-table-container">
            <table id="brand-contacts-table">
                <thead><tr><th>Brand</th><th>Email</th><th>Phone</th><th>Action</th></tr></thead>
                <tbody id="brand-contacts-body"></tbody>
            </table>
        </div>
        <div style="margin-top:10px; padding:10px; background-color:#333; border-radius:5px; border:1px solid var(--border-color);">
            <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <input type="text" id="new-bc-brand" placeholder="Brand name" style="padding:5px 8px; font-size:0.85em; border-radius:4px; border:1px solid var(--border-color); background:var(--input-bg); color:var(--input-text); width:120px;">
                <input type="text" id="new-bc-email" inputmode="email" autocomplete="off" placeholder="Email; email" style="padding:5px 8px; font-size:0.85em; border-radius:4px; border:1px solid var(--border-color); background:var(--input-bg); color:var(--input-text); width:280px;">
                <input type="text" id="new-bc-phone" placeholder="Phone (optional)" style="padding:5px 8px; font-size:0.85em; border-radius:4px; border:1px solid var(--border-color); background:var(--input-bg); color:var(--input-text); width:150px;">
                <button type="button" id="add-brand-contact-btn" style="padding:5px 12px; font-size:0.85em; border-radius:4px; border:none; cursor:pointer; background:#28a745; color:white;">Add</button>
            </div>
        </div>
    </div>

    <!-- LGA TAB -->
    <div class="tab-content" id="tab-lga">
        <h2>LGA Contact Details</h2>
        <p style="font-size:0.85em;color:#aaa;margin-bottom:10px;">Edit LGA email details below. Changes auto-save on edit.</p>
        <div class="log-table-container">
            <table id="lga-contacts-table">
                <thead><tr><th>LGA</th><th>Email</th><th>Action</th></tr></thead>
                <tbody id="lga-contacts-body"></tbody>
            </table>
        </div>
        <div style="margin-top:10px; padding:10px; background-color:#333; border-radius:5px; border:1px solid var(--border-color);">
            <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                <input type="text" id="new-lga-name" placeholder="LGA name" style="padding:5px 8px; font-size:0.85em; border-radius:4px; border:1px solid var(--border-color); background:var(--input-bg); color:var(--input-text); width:200px;">
                <input type="email" id="new-lga-email" placeholder="Email" style="padding:5px 8px; font-size:0.85em; border-radius:4px; border:1px solid var(--border-color); background:var(--input-bg); color:var(--input-text); width:200px;">
                <button type="button" id="add-lga-contact-btn" style="padding:5px 12px; font-size:0.85em; border-radius:4px; border:none; cursor:pointer; background:#28a745; color:white;">Add</button>
            </div>
        </div>
    </div>

    <!-- ERROR LOG TAB -->
    <div class="tab-content" id="tab-errors">
        <h2>Recent Error Log (last 50 lines)</h2>
        <p style="font-size:0.85em;color:#aaa;margin-bottom:8px;">From the application error log in this directory (not cPanel&#39;s global log).</p>
        <pre class="error-log-pre" id="error-log-content"><?php echo htmlspecialchars($adminErrorLogText, ENT_QUOTES, 'UTF-8'); ?></pre>
    </div>

<script>window.ADMIN_CSRF = <?php echo json_encode($adminCsrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
<script>
'use strict';
document.addEventListener('DOMContentLoaded', () => {

    const ADMIN_CSRF = window.ADMIN_CSRF || '';

    function adminMutate(url, options) {
        options = options || {};
        const headers = Object.assign({}, options.headers || {});
        headers['X-Admin-CSRF'] = ADMIN_CSRF;
        options.headers = headers;
        return fetch(url, options);
    }

    function adminPost(action, payload) {
        return adminMutate('admin.php?action=' + encodeURIComponent(action), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload || {}),
        });
    }

    // --- Tab switching ---
    const tabBtns = document.querySelectorAll('.tab-btn');
    const tabContents = document.querySelectorAll('.tab-content');
    tabBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            tabBtns.forEach(b => b.classList.remove('active'));
            tabContents.forEach(c => c.classList.remove('active'));
            btn.classList.add('active');
            document.getElementById('tab-' + btn.dataset.tab).classList.add('active');

            if (btn.dataset.tab === 'logs') {
                initAdminMap();
                loadMapAgeSetting();
                if (!logsLoaded) loadLogs();
                else if (adminMap) { setTimeout(() => { adminMap.invalidateSize(); }, 200); }
            }

            // Lazy load other tabs
            if (btn.dataset.tab === 'brands' && !brandsLoaded) loadBrandContacts();
            if (btn.dataset.tab === 'lga' && !lgaLoaded) loadLgaContacts();
            if (btn.dataset.tab === 'errors' && !errorsLoaded) loadErrorLog();
            if (btn.dataset.tab === 'brand_accounts' && !brandAccountsLoaded) loadBrandAccounts();
        });
    });

    /** Escape HTML */
    function esc(text) {
        if (!text) return '';
        const el = document.createElement('span');
        el.textContent = text;
        return el.innerHTML;
    }

    /** Show a brief fade-in/out toast notification */
    function showToast(msg, duration) {
        duration = duration || 1500;
        const toast = document.getElementById('admin-toast');
        if (!toast) return;
        toast.textContent = msg;
        toast.classList.add('show');
        setTimeout(() => { toast.classList.remove('show'); }, duration);
    }

    // =====================================================================
    // ADMIN MAP (Leaflet) -- shown on Manage Logs tab
    // =====================================================================

    // Fix Leaflet default icon paths
    delete L.Icon.Default.prototype._getIconUrl;
    L.Icon.Default.mergeOptions({
        iconRetinaUrl: 'https://unpkg.com/leaflet@1.9.4/dist/images/marker-icon-2x.png',
        iconUrl: 'https://unpkg.com/leaflet@1.9.4/dist/images/marker-icon.png',
        shadowUrl: 'https://unpkg.com/leaflet@1.9.4/dist/images/marker-shadow.png'
    });

    let adminMap = null;
    let adminCluster = null;
    const adminMarkerMap = {}; // Maps rowId to Leaflet marker

    function initAdminMap() {
        if (adminMap) return;
        const mapEl = document.getElementById('admin-map');
        if (!mapEl || typeof L === 'undefined') return;
        adminMap = L.map('admin-map').setView([-31.9523, 115.8613], 10);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="http://www.openstreetmap.org/copyright">OpenStreetMap</a>'
        }).addTo(adminMap);
        adminCluster = L.markerClusterGroup();
        adminMap.addLayer(adminCluster);
    }

    /** Coloured marker icons */
    const adminMarkerIcons = {
        blue: new L.Icon({
            iconUrl: 'https://raw.githubusercontent.com/pointhi/leaflet-color-markers/master/img/marker-icon-2x-blue.png',
            shadowUrl: 'https://unpkg.com/leaflet@1.9.4/dist/images/marker-shadow.png',
            iconSize: [25, 41], iconAnchor: [12, 41], popupAnchor: [1, -34], shadowSize: [41, 41]
        }),
        orange: new L.Icon({
            iconUrl: 'https://raw.githubusercontent.com/pointhi/leaflet-color-markers/master/img/marker-icon-2x-orange.png',
            shadowUrl: 'https://unpkg.com/leaflet@1.9.4/dist/images/marker-shadow.png',
            iconSize: [25, 41], iconAnchor: [12, 41], popupAnchor: [1, -34], shadowSize: [41, 41]
        }),
        green: new L.Icon({
            iconUrl: 'https://raw.githubusercontent.com/pointhi/leaflet-color-markers/master/img/marker-icon-2x-green.png',
            shadowUrl: 'https://unpkg.com/leaflet@1.9.4/dist/images/marker-shadow.png',
            iconSize: [25, 41], iconAnchor: [12, 41], popupAnchor: [1, -34], shadowSize: [41, 41]
        }),
        red: new L.Icon({
            iconUrl: 'https://raw.githubusercontent.com/pointhi/leaflet-color-markers/master/img/marker-icon-2x-red.png',
            shadowUrl: 'https://unpkg.com/leaflet@1.9.4/dist/images/marker-shadow.png',
            iconSize: [25, 41], iconAnchor: [12, 41], popupAnchor: [1, -34], shadowSize: [41, 41]
        })
    };

    function getAdminMarkerIcon(log) {
        let normalIcon = adminMarkerIcons.blue;
        if (log.collectedBy && !log.collectionReversed) normalIcon = adminMarkerIcons.green;
        else if ((log.notifiedBrands && log.notifiedBrands.length > 0) || log.notifiedLga) normalIcon = adminMarkerIcons.orange;
        return window.TrolleyMarkerAge ? TrolleyMarkerAge.iconFor(log, normalIcon) : normalIcon;
    }

    async function loadMapAgeSetting() {
        const input = document.getElementById('grey-marker-age-days');
        try {
            const resp = await fetch('admin.php?action=map_settings');
            const data = await resp.json();
            const days = data && data.status === 'success' ? data.greyMarkerAgeDays : 0;
            const recentDays = data && data.status === 'success' ? data.recentReportAgeDays : 14;
            if (window.TrolleyMarkerAge) TrolleyMarkerAge.setAgeDays(days);
            if (input) input.value = String(days || 0);
            const recentInput = document.getElementById('recent-report-age-days');
            if (recentInput) recentInput.value = String(recentDays ?? 14);
        } catch (e) {
            console.error('Map setting load error:', e);
        }
    }

    /** Populate admin map markers from log data */
    function populateAdminMap(logs) {
        initAdminMap();
        if (!adminMap || !adminCluster) return;
        adminCluster.clearLayers();
        // Clear old marker refs
        Object.keys(adminMarkerMap).forEach(k => delete adminMarkerMap[k]);

        let markersFound = 0;
        logs.forEach((log, index) => {
            const lat = parseFloat(log.latitude);
            const lon = parseFloat(log.longitude);
            if (isNaN(lat) || isNaN(lon) || Math.abs(lat) > 90 || Math.abs(lon) > 180) return;

            const marker = L.marker([lat, lon], { icon: getAdminMarkerIcon(log) });
            const brands = Array.isArray(log.brands) ? log.brands.map(b => esc(b)).join(', ') : 'N/A';
            const ts = log.serverTimestampUTC || log.timestamp || '';
            const dateStr = ts ? formatAdminDate(ts) + ' ' + formatAdminTime(ts) : 'N/A';
            const suburb = log.suburb ? esc(log.suburb) : '';
            const state = log.state ? esc(log.state) : '';
            const location = suburb && state ? suburb + ', ' + state : suburb || state || '';

            let popup = '<b>Brand:</b> ' + brands + '<br>';
            popup += '<b>Listed:</b> ' + dateStr + '<br>';
            const reportCount = Number(log.reportCount) || 1;
            if (reportCount > 1 && Array.isArray(log.reportedAt) && log.reportedAt.length) {
                popup += '<b>Reported ' + reportCount + ' times:</b> ' + log.reportedAt.map(function (value) { return esc(formatAdminDate(value)); }).join(', ') + '<br>';
            }

            // Status
            const hasNotified = (log.notifiedBrands && log.notifiedBrands.length > 0) || log.notifiedLga;
            const isCollected = log.collectedBy && !log.collectionReversed;
            let statusParts = [];
            if (log.notifiedBrands && log.notifiedBrands.length > 0) {
                const d = formatAdminDate(log.serverTimestampUTC);
                statusParts.push('Reported to ' + log.notifiedBrands.join(', ') + (d !== 'N/A' ? ' ' + d : ''));
            }
            if (log.notifiedLga && log.lgaName) {
                const d = formatAdminDate(log.serverTimestampUTC);
                statusParts.push('Reported to ' + esc(log.lgaName) + (d !== 'N/A' ? ' ' + d : ''));
            }
            if (isCollected) {
                const d = log.collectedAt ? formatAdminDate(log.collectedAt) : '';
                statusParts.push('Collected by ' + esc(log.collectedBy) + (d ? ' ' + d : ''));
            }
            if (statusParts.length > 0) {
                popup += '<b>Status:</b> ' + statusParts.join('; ') + '<br>';
            }
            if (location) { popup += '<b>Location:</b> ' + location + '<br>'; }

            marker.bindPopup(popup);
            adminCluster.addLayer(marker);

            const rowId = 'admin-log-' + (log.id || index);
            adminMarkerMap[rowId] = marker;
            markersFound++;
        });

        if (markersFound > 0) {
            const bounds = adminCluster.getBounds();
            if (bounds.isValid()) { adminMap.fitBounds(bounds, { padding: [50, 50], maxZoom: 16 }); }
        }
        adminMap.invalidateSize();
    }

    /** Render a horizontal bar chart */
    function renderBarChart(containerId, data, maxBars) {
        const container = document.getElementById(containerId);
        if (!container) return;
        const entries = Object.entries(data).slice(0, maxBars || 20);
        if (entries.length === 0) { container.innerHTML = '<p style="color:#aaa;font-size:0.85em;">No data.</p>'; return; }
        const maxVal = Math.max(...entries.map(e => e[1]));
        let html = '';
        entries.forEach(([label, value]) => {
            const pct = maxVal > 0 ? (value / maxVal) * 100 : 0;
            html += '<div class="bar-row">';
            html += '<span class="bar-label">' + esc(label) + '</span>';
            html += '<div class="bar-fill" style="width:' + pct + '%;"></div>';
            html += '<span class="bar-value">' + value + '</span>';
            html += '</div>';
        });
        container.innerHTML = html;
    }

    const mapAgeForm = document.getElementById('map-age-form');
    if (mapAgeForm) {
        mapAgeForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const input = document.getElementById('grey-marker-age-days');
            const days = input ? Number(input.value) : NaN;
            try {
                const recentInput = document.getElementById('recent-report-age-days');
                const recentDays = recentInput ? Number(recentInput.value) : 14;
                const resp = await adminPost('save_map_settings', { greyMarkerAgeDays: days, recentReportAgeDays: recentDays });
                const data = await resp.json();
                if (!resp.ok || data.status !== 'success') {
                    showToast((data && data.message) || 'Could not save the map setting.', 2500);
                    return;
                }
                if (window.TrolleyMarkerAge) TrolleyMarkerAge.setAgeDays(data.greyMarkerAgeDays);
                if (input) input.value = String(data.greyMarkerAgeDays);
                if (recentInput) recentInput.value = String(data.recentReportAgeDays);
                showToast(data.message, 2500);
                if (logsLoaded && adminLogs) populateAdminMap(adminLogs);
            } catch (e) {
                showToast('Could not save the map setting.', 2500);
            }
        });
    }

    // --- Load Stats (auto on page load) ---
    async function loadStats() {
        try {
            const resp = await fetch('admin.php?action=stats');
            const data = await resp.json();
            document.getElementById('stat-total').textContent = data.totalReports;
            document.getElementById('stat-brands').textContent = Object.keys(data.brandCounts).length;
            document.getElementById('stat-suburbs').textContent = Object.keys(data.suburbCounts).length;

            const todayPerth = data.todayPerth || '';
            document.getElementById('stat-today').textContent = data.dailyCounts[todayPerth] || 0;

            renderBarChart('brand-chart', data.brandCounts, 15);
            renderBarChart('suburb-chart', data.suburbCounts, 10);
            renderBarChart('condition-chart', data.conditionCounts, 10);

            renderBarChart('daily-chart', data.last30Days || {}, 30);
            document.getElementById('stat-overall-store-km').textContent = formatStoreKm(data.overallNearestStoreAvgKm);
            renderBrandStoreStats(data.brandStoreStats || [], data);
        } catch (e) { console.error('Stats load error:', e); }

        // Also load collection stats into the same tab
        try {
            const statsResp = await fetch('admin.php?action=collection_stats');
            const cs = await statsResp.json();
            document.getElementById('stat-collections-active').textContent = cs.activeCollections;
            document.getElementById('stat-collections-reversed').textContent = cs.reversedCount;
            document.getElementById('stat-collections-avg').textContent = cs.avgDaysToCollect !== null ? cs.avgDaysToCollect + 'd' : '-';

            const brandBody = document.getElementById('collection-stats-body');
            brandBody.innerHTML = '';
            if (cs.perBrand && cs.perBrand.length > 0) {
                cs.perBrand.forEach(bs => {
                    const tr = document.createElement('tr');
                    tr.innerHTML = '<td>' + esc(bs.brandName) + '</td>'
                        + '<td>' + bs.activeCollections + '</td>'
                        + '<td>' + bs.reversedCount + '</td>'
                        + '<td>' + (bs.avgDaysToCollect !== null ? bs.avgDaysToCollect + 'd' : '-') + '</td>';
                    brandBody.appendChild(tr);
                });
            } else {
                brandBody.innerHTML = '<tr><td colspan="4" style="text-align:center;color:#aaa;">No collections yet.</td></tr>';
            }
        } catch (e) { console.error('Collection stats load error:', e); }
    }
    loadStats();

    function brandStoreLabel(brand) {
        return brand === 'BigW' ? 'Big W' : brand;
    }

    function formatStoreKm(value) {
        if (value === null || value === undefined || value === '') return '-';
        return Number(value).toFixed(2) + ' km';
    }

    function renderBrandStoreStats(rows, totals) {
        const summary = document.getElementById('brand-store-summary-body');
        const details = document.getElementById('brand-store-details');
        summary.innerHTML = '';
        details.innerHTML = '';
        totals = totals || {};

        if (!rows.length) {
            summary.innerHTML = '<tr><td colspan="4" style="text-align:center;color:#aaa;">No store statistics yet.</td></tr>';
            return;
        }

        rows.forEach(function (row) {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td>' + esc(brandStoreLabel(row.brand)) + '</td>'
                + '<td class="num">' + Number(row.reportCount || 0) + '</td>'
                + '<td class="num">' + Number(row.rereportCount || 0) + '</td>'
                + '<td class="num">' + formatStoreKm(row.avgDistanceKm) + '</td>';
            summary.appendChild(tr);

            const block = document.createElement('div');
            block.className = 'store-brand-block';
            const heading = document.createElement('h3');
            heading.textContent = brandStoreLabel(row.brand) + ' stores';
            block.appendChild(heading);

            const wrap = document.createElement('div');
            wrap.className = 'log-table-container';
            const table = document.createElement('table');
            table.className = 'store-stats-table';
            table.innerHTML = '<thead><tr>'
                + '<th>Store</th><th>Suburb</th>'
                + '<th class="num">Reports</th>'
                + '<th class="num">Re-reports</th>'
                + '<th class="num">Avg distance</th>'
                + '</tr></thead>';
            const tbody = document.createElement('tbody');
            const stores = Array.isArray(row.stores) ? row.stores : [];
            if (!stores.length) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:#aaa;">No stores listed.</td></tr>';
            } else {
                stores.forEach(function (store) {
                    const storeTr = document.createElement('tr');
                    storeTr.innerHTML = '<td>' + esc(store.name) + '</td>'
                        + '<td>' + esc(store.suburb) + '</td>'
                        + '<td class="num">' + Number(store.reportCount || 0) + '</td>'
                        + '<td class="num">' + Number(store.rereportCount || 0) + '</td>'
                        + '<td class="num">' + formatStoreKm(store.avgDistanceKm) + '</td>';
                    tbody.appendChild(storeTr);
                });
            }
            table.appendChild(tbody);
            wrap.appendChild(table);
            block.appendChild(wrap);
            details.appendChild(block);
        });

        const totalTr = document.createElement('tr');
        totalTr.className = 'store-stats-total';
        totalTr.innerHTML = '<td>All brands</td>'
            + '<td class="num">' + Number(totals.overallNearestStoreCount || 0) + '</td>'
            + '<td class="num">' + Number(totals.overallNearestStoreRereportCount || 0) + '</td>'
            + '<td class="num">' + formatStoreKm(totals.overallNearestStoreAvgKm) + '</td>';
        summary.appendChild(totalTr);
    }

    // --- Load Logs ---
    let logsLoaded = false;
    let adminLogs = []; // Store for detail row lookups

    /** Brand abbreviation mapping */
    const customBrandText = {
        'Coles': 'CO', 'Woolworths': 'WO', 'Aldi': 'AL', 'IGA': 'IG',
        'Kmart': 'KM', 'BigW': 'BI', 'Bunnings': 'BU', 'Spudshed': 'SP', 'Other': 'OT'
    };

    /** State abbreviation mapping */
    const stateAbbreviations = {
        'Western Australia': 'WA', 'South Australia': 'SA', 'New South Wales': 'NSW',
        'Queensland': 'QLD', 'Victoria': 'VIC', 'Tasmania': 'TAS',
        'Northern Territory': 'NT', 'Australian Capital Territory': 'ACT'
    };

    function getStateAbbr(name) { return name ? (stateAbbreviations[name] || name) : ''; }

    function formatAdminDate(ts) {
        if (!ts) return 'N/A';
        try {
            const d = new Date(ts);
            if (isNaN(d.getTime())) return ts;
            return d.toLocaleString('en-AU', { timeZone: 'Australia/Perth', dateStyle: 'short' });
        } catch (e) { return ts; }
    }

    function formatAdminTime(ts) {
        if (!ts) return '';
        try {
            const d = new Date(ts);
            if (isNaN(d.getTime())) return '';
            return d.toLocaleString('en-AU', { timeZone: 'Australia/Perth', timeStyle: 'short', hour12: true });
        } catch (e) { return ''; }
    }

    async function loadLogs() {
        try {
            const resp = await fetch('api_logs.php');
            const logs = groupTrolleyLogs(await resp.json());
            adminLogs = logs;
            const tbody = document.getElementById('admin-logs-body');
            tbody.innerHTML = '';

            logs.forEach((log, index) => {
                const rowId = 'admin-log-' + (log.id || index);
                const reportId = log.id || 0;
                const tr = document.createElement('tr');
                tr.dataset.rowId = rowId;

                // Brand cell -- toggle buttons (matching view_logs.php)
                const tdBrand = document.createElement('td');
                const brandGroup = document.createElement('div');
                brandGroup.className = 'brand-button-group';
                const brands = Array.isArray(log.brands) ? log.brands : [];
                if (brands.length > 0) {
                    brands.forEach(brand => {
                        const btn = document.createElement('button');
                        btn.className = 'brand-toggle';
                        btn.textContent = customBrandText[brand] || brand;
                        btn.dataset.brand = brand;
                        btn.dataset.targetRowId = rowId;
                        btn.type = 'button';
                        if (brands.indexOf(brand) === 0 && typeof appendReportCountBadge === 'function') {
                            appendReportCountBadge(btn, log.reportCount);
                        }
                        brandGroup.appendChild(btn);
                    });
                } else { brandGroup.textContent = 'N/A'; }
                tdBrand.appendChild(brandGroup);

                // Date cell
                const tdDate = document.createElement('td');
                const timestamp = log.serverTimestampUTC || log.timestamp;
                tdDate.textContent = formatAdminDate(timestamp);
                const timeSpan = document.createElement('span');
                timeSpan.style.cssText = 'margin-left:5px;font-size:0.9em;opacity:0.8;';
                timeSpan.textContent = formatAdminTime(timestamp);
                tdDate.appendChild(timeSpan);

                // Location cell -- map link (matching view_logs.php)
                const tdMap = document.createElement('td');
                if (log.latitude && log.longitude) {
                    const lat = log.latitude;
                    const lon = log.longitude;
                    if (Math.abs(parseFloat(lat)) <= 90 && Math.abs(parseFloat(lon)) <= 180) {
                        const mapLink = document.createElement('a');
                        mapLink.href = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(lat) + ',' + encodeURIComponent(lon);
                        mapLink.target = '_blank';
                        mapLink.rel = 'noopener noreferrer';
                        mapLink.className = 'map-btn';
                        const suburb = log.suburb || '';
                        const stateAbbr = getStateAbbr(log.state || '');
                        let btnText = 'Map';
                        if (suburb && stateAbbr) { btnText = suburb + ', ' + stateAbbr; }
                        else if (suburb) { btnText = suburb; }
                        else if (stateAbbr) { btnText = stateAbbr; }
                        mapLink.textContent = btnText;
                        tdMap.appendChild(mapLink);
                    } else { tdMap.textContent = 'Invalid'; }
                } else { tdMap.textContent = ''; }

                // Action cell
                const tdAction = document.createElement('td');
                const isCollected = ((log.collectedBy && log.collectedBy !== null) || (log.collectedAt && log.collectedAt !== null)) && !log.collectionReversed;
                const bs = 'margin:1px;padding:3px 6px;font-size:0.7em;border:none;border-radius:3px;cursor:pointer;color:white;';
                let actions = '<button class="aa" data-id="' + reportId + '" data-act="delete" style="' + bs + 'background:var(--error-color);">Del</button>';
                if (isCollected) {
                    actions += ' <button class="aa" data-id="' + reportId + '" data-act="uncollect" style="' + bs + 'background:#ff9800;">Uncollect</button>';
                } else {
                    actions += ' <button class="aa" data-id="' + reportId + '" data-act="collect" style="' + bs + 'background:#28a745;">Mark Collected</button>';
                }
                tdAction.innerHTML = actions;

                tr.appendChild(tdBrand);
                tr.appendChild(tdDate);
                tr.appendChild(tdMap);
                tr.appendChild(tdAction);
                tbody.appendChild(tr);
            });
            logsLoaded = true;

            // Populate admin map with markers
            await loadMapAgeSetting();
            populateAdminMap(logs);
            setTimeout(() => { adminMap.invalidateSize(); }, 200);
        } catch (e) { console.error('Logs load error:', e); }
    }

    /** Toggle detail row for admin logs (matching view_logs.php) */
    function toggleAdminDetailRow(button) {
        const brand = button.dataset.brand;
        const targetRowId = button.dataset.targetRowId;
        const mainRow = document.querySelector('#admin-logs-body tr[data-row-id="' + targetRowId + '"]');
        if (!mainRow) return;

        const detailRowId = 'detail-' + targetRowId + '-' + brand;
        const existing = document.getElementById(detailRowId);

        // Close all detail rows
        document.querySelectorAll('#admin-logs-body .detail-row').forEach(row => {
            if (row.id !== detailRowId) row.remove();
        });
        if (existing) { existing.remove(); return; }

        // Find the log by rowId
        const index = parseInt(targetRowId.replace('admin-log-', ''));
        const logData = adminLogs.find(l => l.id === index) || adminLogs[index];
        if (!logData) return;

        // Pan map to this marker and open its popup
        const marker = adminMarkerMap[targetRowId];
        if (marker) {
            adminCluster.zoomToShowLayer(marker, () => {
                marker.openPopup();
            });
        }

        try {
            const detailRow = document.createElement('tr');
            detailRow.id = detailRowId;
            detailRow.classList.add('detail-row');
            const detailCell = document.createElement('td');
            detailCell.colSpan = 4;

            let html = '<div class="detail-content">';
            html += '<h4>Details for ' + esc(brand) + ' Trolley</h4>';
            const chain = Array.isArray(logData.chain) && logData.chain.length ? logData.chain : [logData];
            chain.forEach(function (report, index) {
                html += chain.length > 1 ? '<div class="report-history-item">' : '';
                if (chain.length > 1) {
                    const stamp = report.serverTimestampUTC || report.timestamp || '';
                    const when = stamp ? (formatAdminDate(stamp) + ' ' + formatAdminTime(stamp)).trim() : '';
                    html += '<span class="report_status"><strong>' + (report.originalReportId ? 'Re-report' : 'Report') + ' ' + (index + 1) + ':</strong> ' + esc(when) + '</span>';
                }
                const conditions = (typeof report.conditions === 'object' && report.conditions !== null) ? report.conditions : {};
                const brandConditions = conditions[brand] || [];
                const comments = report.comments || '';
                if (brandConditions.length > 0) {
                    html += '<span class="conditions_yes"><strong>Conditions Reported:</strong> ' + esc(brandConditions.join(', ')) + '</span>';
                } else if (chain.length === 1 || !report.originalReportId) {
                    html += '<span class="no-details">No specific conditions reported.</span>';
                }
                if (comments) {
                    html += '<span class="add_comments"><strong>General Comments:</strong> ' + esc(comments).replace(/\n/g, '<br>') + '</span>';
                }
                const statusParts = [];
                const d = formatAdminDate(report.serverTimestampUTC);
                if (report.notifiedBrands && report.notifiedBrands.length > 0) {
                    statusParts.push('Reported to ' + report.notifiedBrands.map(esc).join(', ') + (d !== 'N/A' ? ' at ' + d : ''));
                }
                if (report.notifiedLga && report.lgaName) {
                    statusParts.push('Reported to ' + esc(report.lgaName) + (d !== 'N/A' ? ' at ' + d : ''));
                }
                if (statusParts.length > 0) {
                    html += '<span class="report_status"><strong>Status:</strong> ' + statusParts.join('; ') + '</span>';
                } else if (chain.length > 1 && report.originalReportId) {
                    html += '<span class="no-details">Reported again.</span>';
                }
                html += chain.length > 1 ? '</div>' : '';
            });
            const isCollected = logData.collectedBy && !logData.collectionReversed;
            if (isCollected) {
                const d = logData.collectedAt ? formatAdminDate(logData.collectedAt) : '';
                html += '<span class="report_status"><strong>Status:</strong> Reported as "collected" by ' + esc(logData.collectedBy) + (d ? ' at ' + d : '') + '</span>';
            }

            html += '</div>';
            detailCell.innerHTML = html;
            detailRow.appendChild(detailCell);
            mainRow.parentNode.insertBefore(detailRow, mainRow.nextSibling);
        } catch (error) { console.error('Detail row error:', error); }
    }

    // Delegated action handler -- attached once, outside loadLogs
    document.getElementById('admin-logs-body').addEventListener('click', async (e) => {
        // Brand toggle for detail rows
        const toggleBtn = e.target.closest('.brand-toggle');
        if (toggleBtn) { toggleAdminDetailRow(toggleBtn); return; }

        const btn = e.target.closest('.aa');
        if (!btn) return;
        const id = btn.dataset.id;
        const act = btn.dataset.act;

        if (act === 'delete') {
            const deleting = adminLogs.find(function (log) { return Number(log.id) === Number(id); });
            const extra = deleting && Number(deleting.reportCount) > 1 ? ' and its re-reports' : '';
            if (!confirm('Delete report #' + id + extra + '? This cannot be undone.')) return;
            try {
                const resp = await adminPost('delete', { id: Number(id) });
                const result = await resp.json();
                if (result.status === 'success') { logsLoaded = false; loadLogs(); loadStats(); }
                else { alert('Error: ' + result.message); }
            } catch (err) { alert('Failed: ' + err.message); }
            return;
        }

        if (act === 'uncollect') {
            if (!confirm('Mark report #' + id + ' as not collected?')) return;
            try {
                const resp = await adminPost('reverse_collection', { id: Number(id), notes: 'Uncollected by admin' });
                const result = await resp.json();
                if (result.status === 'success') { logsLoaded = false; loadLogs(); loadStats(); }
                else { alert('Error: ' + result.message); }
            } catch (err) { alert('Failed: ' + err.message); }
            return;
        }

        if (act === 'collect') {
            try {
                const resp = await adminPost('mark_collected', { id: Number(id) });
                const result = await resp.json();
                if (result.status === 'success') { logsLoaded = false; loadLogs(); loadStats(); }
                else { alert('Error: ' + result.message); }
            } catch (err) { alert('Failed: ' + err.message); }
        }
    });

    // --- Load Brand Contacts (editable) ---
    let brandsLoaded = false;
    let brandContactsData = {};
    async function loadBrandContacts() {
        try {
            const resp = await fetch('brand_contacts.json?_=' + Date.now());
            brandContactsData = await resp.json();
            renderBrandContacts();
            brandsLoaded = true;
        } catch (e) { console.error('Brand contacts load error:', e); }
    }

    function renderBrandContacts() {
        const tbody = document.getElementById('brand-contacts-body');
        tbody.innerHTML = '';
        Object.entries(brandContactsData).forEach(([key, info]) => {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td>' + esc(info.displayName || key) + '</td>'
                + '<td><input type="text" inputmode="email" autocomplete="off" value="' + esc(info.email || '') + '" data-brand="' + esc(key) + '" data-field="email" placeholder="Email; email" style="width:280px;padding:3px 6px;font-size:0.8em;border:1px solid var(--border-color);border-radius:3px;background:var(--input-bg);color:var(--input-text);"></td>'
                + '<td><input type="text" value="' + esc(info.phone || '') + '" data-brand="' + esc(key) + '" data-field="phone" style="width:140px;padding:3px 6px;font-size:0.8em;border:1px solid var(--border-color);border-radius:3px;background:var(--input-bg);color:var(--input-text);"></td>'
                + '<td><button onclick="deleteBrandContact(\'' + esc(key) + '\')" style="padding:3px 8px;font-size:0.75em;border:none;border-radius:3px;cursor:pointer;background:var(--error-color);color:white;">Del</button></td>';
            tbody.appendChild(tr);
        });
        // Save on input change
        tbody.querySelectorAll('input').forEach(input => {
            input.addEventListener('change', () => {
                const brand = input.dataset.brand;
                const field = input.dataset.field;
                if (brandContactsData[brand]) {
                    brandContactsData[brand][field] = input.value;
                    saveBrandContacts();
                }
            });
        });
    }

    async function saveBrandContacts() {
        try {
            const resp = await adminPost('save_brand_contacts', brandContactsData);
            const result = await resp.json();
            if (result.status === 'success') { showToast('Saved'); }
            else { console.error('Save brand contacts failed:', result.message); showToast(result.message || 'Save failed'); }
        } catch (e) { console.error('Save brand contacts error:', e); showToast('Save error'); }
    }

    window.deleteBrandContact = function(key) {
        if (!confirm('Delete brand contact for ' + key + '?')) return;
        delete brandContactsData[key];
        saveBrandContacts();
        renderBrandContacts();
    };

    document.getElementById('add-brand-contact-btn').addEventListener('click', () => {
        const brand = document.getElementById('new-bc-brand').value.trim();
        const email = document.getElementById('new-bc-email').value.trim();
        const phone = document.getElementById('new-bc-phone').value.trim();
        if (!brand || !email) { alert('Brand name and email are required.'); return; }
        const emailParts = email.split(/[;,]+/).map(s => s.trim()).filter(Boolean);
        const emailOk = emailParts.length > 0 && emailParts.every(part => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(part));
        if (!emailOk) { alert('Enter valid email addresses separated by ;'); return; }
        brandContactsData[brand] = { displayName: brand, email: emailParts.join(';'), phone: phone };
        saveBrandContacts();
        renderBrandContacts();
        document.getElementById('new-bc-brand').value = '';
        document.getElementById('new-bc-email').value = '';
        document.getElementById('new-bc-phone').value = '';
    });

    // --- Load LGA Contacts (editable) ---
    let lgaLoaded = false;
    let lgaContactsData = [];
    async function loadLgaContacts() {
        try {
            const resp = await fetch('lga_contact_details.json?_=' + Date.now());
            const raw = await resp.json();
            // Normalise: could be object or array
            if (Array.isArray(raw)) { lgaContactsData = raw; }
            else { lgaContactsData = Object.values(raw); }
            renderLgaContacts();
            lgaLoaded = true;
        } catch (e) { console.error('LGA contacts load error:', e); }
    }

    function renderLgaContacts() {
        const tbody = document.getElementById('lga-contacts-body');
        tbody.innerHTML = '';
        lgaContactsData.forEach((info, idx) => {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td>' + esc(info.LGAFullName || '') + '</td>'
                + '<td><input type="email" value="' + esc(info.email || info.Email || '') + '" data-idx="' + idx + '" style="width:250px;padding:3px 6px;font-size:0.8em;border:1px solid var(--border-color);border-radius:3px;background:var(--input-bg);color:var(--input-text);"></td>'
                + '<td><button onclick="deleteLgaContact(' + idx + ')" style="padding:3px 8px;font-size:0.75em;border:none;border-radius:3px;cursor:pointer;background:var(--error-color);color:white;">Del</button></td>';
            tbody.appendChild(tr);
        });
        tbody.querySelectorAll('input').forEach(input => {
            input.addEventListener('change', () => {
                const idx = parseInt(input.dataset.idx);
                lgaContactsData[idx].email = input.value;
                lgaContactsData[idx].Email = input.value;
                saveLgaContacts();
            });
        });
    }

    async function saveLgaContacts() {
        try {
            const resp = await adminPost('save_lga_contacts', lgaContactsData);
            const result = await resp.json();
            if (result.status === 'success') { showToast('Saved'); }
            else { console.error('Save LGA contacts failed:', result.message); showToast('Save failed'); }
        } catch (e) { console.error('Save LGA contacts error:', e); showToast('Save error'); }
    }

    window.deleteLgaContact = function(idx) {
        if (!confirm('Delete LGA contact for ' + (lgaContactsData[idx]?.LGAFullName || 'this entry') + '?')) return;
        lgaContactsData.splice(idx, 1);
        saveLgaContacts();
        renderLgaContacts();
    };

    document.getElementById('add-lga-contact-btn').addEventListener('click', () => {
        const name = document.getElementById('new-lga-name').value.trim();
        const email = document.getElementById('new-lga-email').value.trim();
        if (!name || !email) { alert('LGA name and email are required.'); return; }
        lgaContactsData.push({ LGAFullName: name, email: email, Email: email });
        saveLgaContacts();
        renderLgaContacts();
        document.getElementById('new-lga-name').value = '';
        document.getElementById('new-lga-email').value = '';
    });

    // --- Load Error Log ---
    let errorsLoaded = false;
    async function loadErrorLog() {
        errorsLoaded = true;
    }

    // --- Load Brand Accounts ---
    let brandAccountsLoaded = false;
    async function loadBrandAccounts() {
        try {
            const resp = await fetch('admin.php?action=brand_accounts');
            const accounts = await resp.json();
            const tbody = document.getElementById('brand-accounts-body');
            tbody.innerHTML = '';

            if (!Array.isArray(accounts)) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:#f44336;">Could not load brand accounts. Reload the admin page and try again.</td></tr>';
                return;
            }

            const baseUrl = window.location.origin + '/trolley/brand_portal.php?token=';

            accounts.forEach(acc => {
                const tr = document.createElement('tr');
                const isInternal = String(acc.token || '') === 'ADMIN_INTERNAL' || String(acc.brand_name || '').trim().toLowerCase() === 'admin';
                const portalUrl = baseUrl + acc.token;
                const isActive = parseInt(acc.is_active) === 1;
                const lastLogin = acc.last_login ? new Date(acc.last_login + 'Z').toLocaleString('en-AU', { timeZone: 'Australia/Perth', dateStyle: 'short', timeStyle: 'short', hour12: true }) : 'Never';
                const linkCell = isInternal
                    ? '<span style="color:#aaa;font-size:0.8em;">Internal admin account</span>'
                    : '<input type="text" value="' + esc(portalUrl) + '" readonly style="width:200px;padding:3px 6px;font-size:0.75em;border:1px solid var(--border-color);border-radius:3px;background:var(--input-bg);color:var(--input-text);">'
                    + ' <button onclick="copyToClipboard(\'' + esc(portalUrl) + '\')" style="padding:3px 8px;font-size:0.7em;border:none;border-radius:3px;cursor:pointer;background:var(--copy-button-bg);color:white;">Copy</button>';
                const actions = isInternal
                    ? '<span style="color:#aaa;font-size:0.8em;">Protected</span>'
                    : '<button onclick="emailPortalLink(' + acc.id + ')" style="padding:3px 8px;font-size:0.75em;border:none;border-radius:3px;cursor:pointer;background:#097969;color:white;margin-right:4px;">Email link</button>'
                    + '<button onclick="toggleBrand(' + acc.id + ',' + (isActive ? '0' : '1') + ')" style="padding:3px 8px;font-size:0.75em;border:none;border-radius:3px;cursor:pointer;background:' + (isActive ? 'var(--error-color)' : '#28a745') + ';color:white;margin-right:4px;">' + (isActive ? 'Suspend' : 'Activate') + '</button>'
                    + '<button onclick="regenToken(' + acc.id + ')" style="padding:3px 8px;font-size:0.75em;border:none;border-radius:3px;cursor:pointer;background:var(--button-bg);color:white;margin-right:4px;">New Token</button>'
                    + '<button onclick="deleteBrand(' + acc.id + ')" style="padding:3px 8px;font-size:0.75em;border:none;border-radius:3px;cursor:pointer;background:#666;color:white;">Delete</button>';

                tr.innerHTML = '<td>' + esc(acc.brand_name) + '</td>'
                    + '<td><span style="padding:2px 6px;border-radius:3px;font-size:0.75em;font-weight:bold;'
                    + (isActive ? 'background:#103010;color:#4caf50;"' : 'background:#401010;color:#f44336;"')
                    + '>' + (isActive ? 'Active' : 'Suspended') + '</span></td>'
                    + '<td>' + linkCell + '</td>'
                    + '<td style="font-size:0.8em;">' + lastLogin + '</td>'
                    + '<td>' + actions + '</td>';
                tbody.appendChild(tr);
            });

            if (accounts.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:#aaa;">No brand accounts created yet.</td></tr>';
            }
            brandAccountsLoaded = true;
        } catch (e) {
            console.error('Brand accounts load error:', e);
            const tbody = document.getElementById('brand-accounts-body');
            if (tbody) tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:#f44336;">Could not load brand accounts. Reload the admin page and try again.</td></tr>';
        }
    }

    // Copy portal link to clipboard with toast feedback
    window.copyToClipboard = function(text) {
        navigator.clipboard.writeText(text).then(() => {
            showToast('Copied to clipboard');
        }).catch(() => {
            showToast('Copy failed');
        });
    };

    // Create brand account
    document.getElementById('create-brand-btn').addEventListener('click', async () => {
        const brandName = document.getElementById('new-brand-name').value.trim();
        if (!brandName) { alert('Please enter an account name (e.g. Coles 1).'); return; }
        if (!confirm('Create portal account "' + brandName + '"?')) return;

        try {
            const resp = await adminPost('create_brand', { brand_name: brandName });
            const result = await resp.json();
            if (result.status === 'success') {
                alert('Account created: ' + brandName + '\n\nPortal link:\n' + window.location.origin + '/trolley/brand_portal.php?token=' + result.account.token);
                document.getElementById('new-brand-name').value = '';
                brandAccountsLoaded = false;
                loadBrandAccounts();
            } else {
                alert('Error: ' + result.message);
            }
        } catch (e) { alert('Error: ' + e.message); }
    });

    // Toggle brand active/suspended
    window.toggleBrand = async function(id, active) {
        if (!confirm(active ? 'Activate this account?' : 'Suspend this account?')) return;
        try {
            const resp = await adminPost('toggle_brand', { id: id, active: active });
            const result = await resp.json();
            if (result.status === 'success') { brandAccountsLoaded = false; loadBrandAccounts(); }
            else { alert('Error: ' + result.message); }
        } catch (e) { alert('Error: ' + e.message); }
    };

    // Regenerate token
    window.regenToken = async function(id) {
        if (!confirm('Regenerate access token? The old link will stop working.')) return;
        try {
            const resp = await adminPost('regen_token', { id: id });
            const result = await resp.json();
            if (result.status === 'success') {
                alert('New token generated. New portal link:\n' + window.location.origin + '/trolley/brand_portal.php?token=' + result.token);
                brandAccountsLoaded = false;
                loadBrandAccounts();
            } else { alert('Error: ' + result.message); }
        } catch (e) { alert('Error: ' + e.message); }
    };

    window.emailPortalLink = async function(id) {
        if (!confirm('Email this brand its portal link and usage instructions from trolley@sandgroper.net?')) return;
        try {
            const resp = await adminPost('email_portal_link', { id: id });
            const result = await readAdminResult(resp);
            if (result.status === 'success') {
                alert(result.message);
            } else {
                alert('Error: ' + (result.message || 'Unknown error'));
            }
        } catch (e) { alert('Error: ' + e.message); }
    };

    // Delete brand account
    window.deleteBrand = async function(id) {
        if (!confirm('Delete this brand account permanently? This cannot be undone.')) return;
        try {
            const resp = await adminPost('delete_brand', { id: id });
            const result = await resp.json();
            if (result.status === 'success') { brandAccountsLoaded = false; loadBrandAccounts(); }
            else { alert('Error: ' + result.message); }
        } catch (e) { alert('Error: ' + e.message); }
    };

    async function readAdminResult(resp) {
        const text = await resp.text();
        try {
            return JSON.parse(text);
        } catch (e) {
            throw new Error(resp.ok ? 'The server did not return JSON. Reload the admin page and try again.' : ('Request failed (' + resp.status + '). Reload the admin page and try again.'));
        }
    }

    const applyLocalBtn = document.getElementById('apply-local-tokens-btn');
    if (applyLocalBtn) applyLocalBtn.addEventListener('click', async () => {
        const fileInput = document.getElementById('brand-tokens-file');
        const chosen = fileInput && fileInput.files && fileInput.files[0] ? fileInput.files[0] : null;
        const msg = chosen
            ? ('Apply tokens from ' + chosen.name + '?\n\nAccounts are matched by brand name. Accounts without a valid token will be auto-generated if generate_missing is true. Existing links stop working for updated accounts.')
            : 'Apply tokens from brand_tokens.local.json on the server?\n\nAccounts without a valid token in the file will be auto-generated if generate_missing is true. Existing links stop working for updated accounts.';
        if (!confirm(msg)) return;
        try {
            let resp;
            if (chosen) {
                const body = new FormData();
                body.append('token_file', chosen);
                resp = await adminMutate('admin.php?action=apply_brand_tokens_local', { method: 'POST', body: body });
            } else {
                resp = await adminPost('apply_brand_tokens_local', {});
            }
            const result = await readAdminResult(resp);
            if (result.status === 'success') {
                alert(result.message);
                if (fileInput) fileInput.value = '';
                brandAccountsLoaded = false;
                loadBrandAccounts();
            } else {
                alert('Error: ' + (result.message || 'Unknown error'));
            }
        } catch (e) { alert('Error: ' + e.message); }
    });

    const regenAllBtn = document.getElementById('regen-all-tokens-btn');
    if (regenAllBtn) regenAllBtn.addEventListener('click', async () => {
        const msg = 'Regenerate tokens for ALL brand portal accounts?\n\nEvery existing portal link will stop working. You will need to copy and send new links to each brand.';
        if (!confirm(msg)) return;
        try {
            const resp = await adminPost('regen_all_tokens', {});
            const result = await readAdminResult(resp);
            if (result.status === 'success') {
                alert(result.message || ('Rotated ' + (result.count || 0) + ' token(s).'));
                brandAccountsLoaded = false;
                loadBrandAccounts();
            } else {
                alert('Error: ' + (result.message || 'Unknown error'));
            }
        } catch (e) { alert('Error: ' + e.message); }
    });


});
</script>

<?php endif; ?>

</div>
</body>
</html>