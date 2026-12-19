<?php
declare(strict_types=1);

/**
 * Admin-only brand portal invitation email.
 * Never write portal tokens or full portal URLs to the error log.
 */

const PORTAL_MAIL_FROM_DEFAULT = 'trolley@sandgroper.net';
const PORTAL_MAIL_MAX_PER_WINDOW = 15;
const PORTAL_MAIL_WINDOW_SECONDS = 3600;

function portal_mail_from_address(): string
{
    $config = loadAppConfig();
    $from = isset($config['portal_mail_from']) && is_string($config['portal_mail_from'])
        ? trim($config['portal_mail_from'])
        : PORTAL_MAIL_FROM_DEFAULT;
    return filter_var($from, FILTER_VALIDATE_EMAIL) ? $from : PORTAL_MAIL_FROM_DEFAULT;
}

function portal_mail_public_base(): string
{
    $config = loadAppConfig();
    $base = isset($config['site_public_base']) && is_string($config['site_public_base'])
        ? rtrim($config['site_public_base'], '/')
        : 'https://sandgroper.net/trolley';
    return $base;
}

function portal_mail_normalize_brand(string $name): string
{
    $compact = preg_replace('/\s+/', '', trim($name));
    return strtolower(is_string($compact) ? $compact : '');
}

/**
 * @param array<string, mixed> $contacts
 * @return list<string>
 */
function portal_mail_recipients_for_account(string $accountName, array $contacts): array
{
    $baseName = preg_replace('/\s+\d+$/', '', trim($accountName));
    $wanted = [
        portal_mail_normalize_brand($accountName),
        portal_mail_normalize_brand(is_string($baseName) ? $baseName : $accountName),
    ];
    foreach ($contacts as $brand => $info) {
        if (!is_string($brand) || !is_array($info)) {
            continue;
        }
        if (!in_array(portal_mail_normalize_brand($brand), $wanted, true)) {
            continue;
        }
        $raw = isset($info['email']) ? (string) $info['email'] : '';
        $normalized = normalize_mailto_recipients($raw);
        if ($normalized === '') {
            return [];
        }
        return explode(',', $normalized);
    }
    return [];
}

function portal_mail_portal_url(string $token): string
{
    return portal_mail_public_base() . '/brand_portal.php?token=' . rawurlencode($token);
}

function portal_mail_subject(string $brandName): string
{
    $brandName = trim(str_replace(["\r", "\n"], '', $brandName));
    return 'WA Trolley Report portal access for ' . $brandName;
}

function portal_mail_body(string $brandName, string $portalUrl): string
{
    $brandName = trim($brandName);
    return "Hello {$brandName} team,\n\n"
        . "WA Trolley Report has a private portal for {$brandName}. "
        . "Use it to see abandoned trolleys reported for your brand and mark them as collected.\n\n"
        . "Your portal link:\n"
        . $portalUrl . "\n\n"
        . "How to use the portal:\n"
        . "1. Open the link above in your browser. Keep it private. Anyone with the link can open the portal.\n"
        . "2. The map and list show trolley reports for your brand only.\n"
        . "3. Open a row to see the date, location, and report details.\n"
        . "4. When the trolley has been picked up, tap Mark Collected.\n"
        . "5. If a trolley was marked collected by mistake, tap Undo.\n"
        . "6. If this link stops working, reply to this email and we will send a new one.\n\n"
        . "This link replaces any earlier portal link for this account.\n\n"
        . "WA Trolley Report\n"
        . portal_mail_public_base() . "\n";
}

function portal_mail_throttle_path(): string
{
    $dir = dirname(__DIR__) . '/data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir . '/portal_mail_throttle.json';
}

/**
 * @return array{allowed: bool, retry_after?: int}
 */
function portal_mail_throttle_check(): array
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($ip === '') {
        return ['allowed' => true];
    }
    $hash = hash('sha256', $ip . '|portal_mail');
    $path = portal_mail_throttle_path();
    $now = time();
    $data = [];
    if (is_file($path)) {
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }
    $hits = [];
    if (isset($data[$hash]) && is_array($data[$hash])) {
        foreach ($data[$hash] as $stamp) {
            if (is_int($stamp) && ($now - $stamp) < PORTAL_MAIL_WINDOW_SECONDS) {
                $hits[] = $stamp;
            }
        }
    }
    if (count($hits) >= PORTAL_MAIL_MAX_PER_WINDOW) {
        $oldest = min($hits);
        return ['allowed' => false, 'retry_after' => max(1, PORTAL_MAIL_WINDOW_SECONDS - ($now - $oldest))];
    }
    $hits[] = $now;
    $data[$hash] = $hits;
    @file_put_contents($path, json_encode($data), LOCK_EX);
    return ['allowed' => true];
}

/**
 * @param list<string> $recipients
 */
function portal_mail_send(array $recipients, string $subject, string $body): bool
{
    $from = portal_mail_from_address();
    $clean = [];
    foreach ($recipients as $email) {
        $email = trim($email);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $clean[] = $email;
        }
    }
    if ($clean === [] || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $subject = str_replace(["\r", "\n"], '', $subject);
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $headers = [
        'From: WA Trolley Report <' . $from . '>',
        'Reply-To: ' . $from,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'X-Mailer: WA Trolley Report',
    ];
    $to = implode(', ', $clean);
    $headerStr = implode("\r\n", $headers);
    if (PHP_OS_FAMILY === 'Windows') {
        return mail($to, $encodedSubject, $body, $headerStr);
    }
    return mail($to, $encodedSubject, $body, $headerStr, '-f' . $from);
}
