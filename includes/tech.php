<?php
/** Quick technical status for the Technical overview and its sidebar badge (no network calls — fast on every page). */
declare(strict_types=1);

/** Each check: ['key', 'status' ok|warn|bad, 'title', 'detail', 'page' (admin page to fix it)]. */
function tech_checks(): array
{
    static $out = null;
    if ($out !== null) return $out;
    global $CONFIG;
    $out = [];
    $add = function (string $key, string $st, string $title, string $detail, string $page) use (&$out) {
        $out[] = ['key' => $key, 'status' => $st, 'title' => $title, 'detail' => $detail, 'page' => $page];
    };
    try {
        // server & security
        $w = php_patch_warning();
        $add('php', $w ? 'bad' : 'ok', 'PHP ' . PHP_VERSION, $w ?: 'Up to date with security patches.', 'health.php');
        $add('https', !empty($CONFIG['force_https']) ? 'ok' : 'warn', 'HTTPS', !empty($CONFIG['force_https']) ? 'All visitors are moved to the secure https:// address.' : 'Visitors on http:// are not moved to https://.', 'health.php');
        $add('install', is_dir(ROOT . '/install') ? 'warn' : 'ok', 'Installer folder', is_dir(ROOT . '/install') ? 'Still on the server (locked). Delete /install when you no longer need it.' : 'Removed.', 'health.php');

        // backups
        $last = (int) setting('backup_last', '0');
        $age = $last ? time() - $last : null;
        $mailed = setting('backup_email') && setting('backup_email_on', '1') === '1';
        $st = $age === null || $age > 3 * 86400 ? 'bad' : ($age > 36 * 3600 || !$mailed ? 'warn' : 'ok');
        $add('backups', $st, 'Backups', ($age === null ? 'No backup yet.' : 'Last ' . tech_ago($age) . '.') . ($mailed ? ' Emailed to ' . setting('backup_email') . '.' : ' Not emailed off the server.')
            . (setting('backup_last_error') ? ' Last problem: ' . setting('backup_last_error') : ''), 'backups.php');

        // mail
        $failed = (int) val("SELECT COUNT(*) FROM email_log WHERE status = 'failed' AND created_at >= ?", [date('Y-m-d H:i:s', time() - 7 * 86400)]);
        $sent = (int) val("SELECT COUNT(*) FROM email_log WHERE status = 'sent' AND created_at >= ?", [date('Y-m-d H:i:s', time() - 7 * 86400)]);
        $ready = mail_ready();
        $add('mail', !$ready ? 'bad' : ($failed > 0 && $failed >= $sent ? 'bad' : ($failed ? 'warn' : 'ok')), 'Mail server',
            !$ready ? 'Not set up — invites, quotes, welcome emails and backup emails cannot be sent.' : "$sent sent, $failed failed in the last 7 days.", 'mail-server.php');

        // web addresses
        $add('pretty', setting('pretty_urls') === '1' ? 'ok' : 'warn', 'Clean web addresses', setting('pretty_urls') === '1' ? 'On — pages show as /tours, not /tours.php.' : 'Off — pages show as /tours.php.', 'health.php');

        // error log
        $log = STORAGE . '/logs/php-error.log';
        $errs = is_file($log) && filesize($log) > 0 ? substr_count((string) file_get_contents($log, false, null, max(0, filesize($log) - 200000)), "PHP Fatal") : 0;
        $add('errors', $errs ? 'warn' : 'ok', 'Error log', $errs ? "$errs serious error(s) recorded. Open Site health to read them, then clear the log." : 'No serious errors recorded.', 'health.php');

        // security
        $fails = (int) val('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND attempted_at >= ?', [date('Y-m-d H:i:s', time() - 86400)]);
        $add('logins', $fails >= 20 ? 'warn' : 'ok', 'Login attempts', $fails ? "$fails failed login(s) in the last 24 hours (blocked automatically after " . LOGIN_MAX_FAILS . ' tries).' : 'No failed logins in the last 24 hours.', 'activity.php?kind=security');

        // analytics & search
        $ga = (string) setting('ga_id'); $gsc = (string) setting('google_verification');
        $add('tracking', $ga && $gsc ? 'ok' : 'warn', 'Analytics & search', ($ga ? 'Google Analytics on (' . $ga . ').' : 'Google Analytics not connected.') . ' ' . ($gsc ? 'Search Console verified.' : 'Search Console not verified.'), 'tracking.php');

        // database
        $v = (int) setting('db_version', '1');
        $add('db', $v >= DB_VERSION ? 'ok' : 'bad', 'Database', $v >= DB_VERSION ? 'Up to date (version ' . $v . ').' : "Needs updating (version $v of " . DB_VERSION . ').', 'database.php');
    } catch (Throwable $e) {
        $add('check', 'warn', 'Status check', 'Could not finish: ' . $e->getMessage(), 'health.php');
    }
    return $out;
}

/** Number of serious problems, for the sidebar badge (super admin only). */
function tech_alerts(): int
{
    return count(array_filter(tech_checks(), fn($c) => $c['status'] === 'bad'));
}

function tech_ago(int $s): string
{
    if ($s < 3600) return max(1, (int) round($s / 60)) . ' min ago';
    if ($s < 86400) return (int) round($s / 3600) . ' h ago';
    return (int) round($s / 86400) . ' day' . ((int) round($s / 86400) === 1 ? '' : 's') . ' ago';
}
