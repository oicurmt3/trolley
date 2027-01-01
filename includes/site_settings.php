<?php
declare(strict_types=1);

/**
 * Site settings stored in SQLite (key/value).
 */

const GREY_MARKER_AGE_DAYS_KEY = 'grey_marker_age_days';
const GREY_MARKER_AGE_DAYS_MAX = 3650;
const RECENT_REPORT_AGE_DAYS_KEY = 'recent_report_age_days';
const RECENT_REPORT_AGE_DAYS_DEFAULT = 14;
const RECENT_REPORT_AGE_DAYS_MAX = 365;

function ensure_site_settings_table(PDO $db): void
{
    $db->exec("
        CREATE TABLE IF NOT EXISTS site_settings (
            setting_key TEXT PRIMARY KEY NOT NULL,
            setting_value TEXT NOT NULL,
            updated_at TEXT DEFAULT (datetime('now'))
        )
    ");
}

/**
 * Days after which a report marker becomes a red dot.
 * 0 means every report keeps its normal marker.
 */
function get_grey_marker_age_days(PDO $db): int
{
    ensure_site_settings_table($db);
    $stmt = $db->prepare('SELECT setting_value FROM site_settings WHERE setting_key = :k LIMIT 1');
    $stmt->execute([':k' => GREY_MARKER_AGE_DAYS_KEY]);
    $raw = $stmt->fetchColumn();
    if ($raw === false || $raw === null || $raw === '') {
        return 0;
    }
    $days = filter_var($raw, FILTER_VALIDATE_INT);
    if ($days === false || $days < 0) {
        return 0;
    }
    if ($days > GREY_MARKER_AGE_DAYS_MAX) {
        return GREY_MARKER_AGE_DAYS_MAX;
    }
    return $days;
}

/**
 * @return int|null Saved day count, or null when the value is invalid.
 */
function normalize_grey_marker_age_days(mixed $value): ?int
{
    if (is_string($value)) {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
    }
    if (is_int($value)) {
        $days = $value;
    } elseif (is_string($value) && preg_match('/^\d+$/', $value)) {
        $days = (int) $value;
    } else {
        return null;
    }
    if ($days < 0 || $days > GREY_MARKER_AGE_DAYS_MAX) {
        return null;
    }
    return $days;
}

function set_grey_marker_age_days(PDO $db, int $days): bool
{
    return set_site_setting_int($db, GREY_MARKER_AGE_DAYS_KEY, $days);
}

/**
 * Days a trolley stays on the home report map.
 * 0 hides recent-report markers.
 */
function get_recent_report_age_days(PDO $db): int
{
    ensure_site_settings_table($db);
    $stmt = $db->prepare('SELECT setting_value FROM site_settings WHERE setting_key = :k LIMIT 1');
    $stmt->execute([':k' => RECENT_REPORT_AGE_DAYS_KEY]);
    $raw = $stmt->fetchColumn();
    if ($raw === false || $raw === null || $raw === '') {
        return RECENT_REPORT_AGE_DAYS_DEFAULT;
    }
    $days = filter_var($raw, FILTER_VALIDATE_INT);
    if ($days === false || $days < 0) {
        return RECENT_REPORT_AGE_DAYS_DEFAULT;
    }
    if ($days > RECENT_REPORT_AGE_DAYS_MAX) {
        return RECENT_REPORT_AGE_DAYS_MAX;
    }
    return $days;
}

/**
 * @return int|null Saved day count, or null when the value is invalid.
 */
function normalize_recent_report_age_days(mixed $value): ?int
{
    if (is_string($value)) {
        $value = trim($value);
        if ($value === '') {
            return RECENT_REPORT_AGE_DAYS_DEFAULT;
        }
    }
    if (is_int($value)) {
        $days = $value;
    } elseif (is_string($value) && preg_match('/^\d+$/', $value)) {
        $days = (int) $value;
    } else {
        return null;
    }
    if ($days < 0 || $days > RECENT_REPORT_AGE_DAYS_MAX) {
        return null;
    }
    return $days;
}

function set_recent_report_age_days(PDO $db, int $days): bool
{
    return set_site_setting_int($db, RECENT_REPORT_AGE_DAYS_KEY, $days);
}

function set_site_setting_int(PDO $db, string $key, int $value): bool
{
    ensure_site_settings_table($db);
    $stmt = $db->prepare("
        INSERT INTO site_settings (setting_key, setting_value, updated_at)
        VALUES (:k, :v, datetime('now'))
        ON CONFLICT(setting_key) DO UPDATE SET
            setting_value = excluded.setting_value,
            updated_at = datetime('now')
    ");
    return $stmt->execute([
        ':k' => $key,
        ':v' => (string) $value,
    ]);
}
