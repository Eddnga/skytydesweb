<?php
/**
 * Database backups.
 * - A full SQL backup (structure + data, importable in phpMyAdmin) is written, gzipped, to storage/backups/.
 * - Automatic: once a day, triggered by normal site traffic (no cron needed) or by cron.php if the host has cron.
 * - A copy can be emailed to an address off the server, so a lost server never means lost data.
 * - The newest N backups are kept; older automatic ones are removed.
 * storage/ is blocked from the web (.htaccess rewrite rule + RedirectMatch).
 */
declare(strict_types=1);

const BACKUP_DIR = ROOT . '/storage/backups';
const BACKUP_EMAIL_MAX = 15 * 1024 * 1024; // most mailboxes accept ~20 MB; base64 adds a third

function db_is_sqlite(): bool
{
    global $CONFIG;
    return ($CONFIG['db']['driver'] ?? 'mysql') === 'sqlite';
}
function table_list(bool $sqlite): array
{
    if ($sqlite) return array_column(rows("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"), 'name');
    return array_map(fn($r) => array_values($r)[0], rows('SHOW TABLES'));
}
function qi(string $name, bool $sqlite): string
{
    return $sqlite ? '"' . str_replace('"', '""', $name) . '"' : '`' . str_replace('`', '``', $name) . '`';
}

/** Writes a full SQL dump through $out (a function that receives text chunks). */
function dump_sql(callable $out): void
{
    $sqlite = db_is_sqlite();
    $pdo = db();
    $out("-- SkyTydes Safaris database backup\n-- Made " . date('Y-m-d H:i') . " (Africa/Nairobi)\n-- Restore with phpMyAdmin → Import (works with the .sql.gz file directly)\n\n");
    if (!$sqlite) $out("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
    foreach (table_list($sqlite) as $t) {
        $q = qi($t, $sqlite);
        $out("-- ----- $t -----\nDROP TABLE IF EXISTS $q;\n");
        if ($sqlite) $out(val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$t]) . ";\n");
        else $out(array_values(row("SHOW CREATE TABLE $q"))[1] . ";\n");
        $st = $pdo->query("SELECT * FROM $q");
        $batch = []; $cols = [];
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $cols = array_keys($r);
            $batch[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : $pdo->quote((string) $v)), $r)) . ')';
            if (count($batch) === 200) {
                $out("INSERT INTO $q (" . implode(',', array_map(fn($c) => qi($c, $sqlite), $cols)) . ") VALUES\n" . implode(",\n", $batch) . ";\n");
                $batch = [];
            }
        }
        if ($batch) $out("INSERT INTO $q (" . implode(',', array_map(fn($c) => qi($c, $sqlite), $cols)) . ") VALUES\n" . implode(",\n", $batch) . ";\n");
        $out("\n");
    }
    if (!$sqlite) $out("SET FOREIGN_KEY_CHECKS = 1;\n");
}

function backup_dir(): string
{
    if (!is_dir(BACKUP_DIR)) @mkdir(BACKUP_DIR, 0750, true);
    foreach (['index.html' => '', '.htaccess' => "Require all denied\nDeny from all\n"] as $f => $c) {
        if (!is_file(BACKUP_DIR . "/$f")) @file_put_contents(BACKUP_DIR . "/$f", $c);
    }
    return BACKUP_DIR;
}

/** Backups on disk, newest first: [name, size, time, auto]. */
function backup_list(): array
{
    $out = [];
    foreach (glob(backup_dir() . '/skytydes-db-*.sql.gz') ?: [] as $f) {
        $out[] = ['name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f), 'auto' => str_contains(basename($f), '-auto')];
    }
    usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}
function backup_path(string $name): ?string
{
    if (!preg_match('/^skytydes-db-[\w-]+\.sql\.gz$/', $name)) return null;
    $p = backup_dir() . '/' . $name;
    return is_file($p) ? $p : null;
}

/**
 * Makes a backup now. $why: 'auto' | 'manual'. Returns ['ok' => bool, 'name', 'size', 'emailed' => ?string, 'error' => ?string].
 * Only one backup runs at a time.
 */
function backup_now(string $why = 'manual', bool $email = true): array
{
    @set_time_limit(300);
    $dir = backup_dir();
    $lock = fopen($dir . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['ok' => false, 'error' => 'Another backup is running — try again in a minute.'];
    $name = 'skytydes-db-' . date('Y-m-d-Hi') . ($why === 'auto' ? '-auto' : '') . '.sql.gz';
    $tmp = "$dir/.$name.part";
    $res = ['ok' => false, 'name' => $name, 'size' => 0, 'emailed' => null, 'error' => null];
    try {
        $gz = gzopen($tmp, 'wb6');
        if (!$gz) throw new RuntimeException('Could not write to storage/backups (check folder permissions).');
        dump_sql(function (string $s) use ($gz) { gzwrite($gz, $s); });
        gzclose($gz);
        if (!rename($tmp, "$dir/$name")) throw new RuntimeException('Could not save the backup file.');
        $res['ok'] = true;
        $res['size'] = filesize("$dir/$name");
        set_setting('backup_last', (string) time());
        set_setting('backup_last_error', '');
        backup_prune();
        $to = trim((string) setting('backup_email'));
        if ($email && $to !== '' && setting('backup_email_on', '1') === '1') $res['emailed'] = backup_email($name, $to);
        audit('backup_made', 'database', null, ['what' => $name . ' (' . human_bytes($res['size']) . ')', 'note' => $why === 'auto' ? 'automatic' : 'manual']
            + ($res['emailed'] ? ['to' => $res['emailed']] : []));
    } catch (Throwable $e) {
        @unlink($tmp);
        $res['error'] = $e->getMessage();
        set_setting('backup_last_error', date('Y-m-d H:i') . ' — ' . mb_substr($e->getMessage(), 0, 200));
        audit('backup_failed', 'database', null, ['note' => mb_substr($e->getMessage(), 0, 200)]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $res;
}

/** Emails a backup file. Returns a short status for the log ("sent to x" / "email failed: …"). */
function backup_email(string $name, string $to): string
{
    $p = backup_path($name);
    if (!$p) return 'email skipped: file missing';
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return 'email skipped: backup email address is not valid';
    if (!mail_ready()) return 'email skipped: mail server not set up';
    $size = filesize($p);
    $site = setting('site_name', 'SkyTydes Safaris');
    $when = date('j M Y, H:i');
    if ($size > BACKUP_EMAIL_MAX) {
        $body = '<p>A database backup was made on ' . h($when) . ' (' . h(human_bytes($size)) . '), but it is too large to attach to an email.</p><p>Download it from <strong>Dashboard → Backups</strong>.</p>';
        $err = send_mail($to, "$site backup — $when (too large to attach)", system_email_html("$site backup", $body), '', 'backup', null, false);
        return $err ? 'email failed: ' . $err : 'notice sent to ' . $to . ' (too large to attach)';
    }
    $body = '<p>Attached is the automatic database backup of <strong>' . h($site) . '</strong> made on ' . h($when) . ' (' . h(human_bytes($size)) . ').</p>'
        . '<p>Keep this email. To restore: open phpMyAdmin on the hosting panel, choose the database, then <strong>Import</strong> and select this file (no need to unzip).</p>'
        . '<p style="font-size:13px;color:#6b776d">It contains bookings, clients, invoices and site content. Photos and files are not included — download those from Dashboard → Backups now and then.</p>';
    $err = send_mail($to, "$site backup — $when", system_email_html("$site backup", $body), '', 'backup', null, false,
        [['name' => $name, 'type' => 'application/gzip', 'data' => file_get_contents($p)]]);
    return $err ? 'email failed: ' . $err : 'sent to ' . $to;
}

/** Keeps the newest N automatic backups (manual ones are kept up to 2N in total). */
function backup_prune(): void
{
    $keep = max(3, min(90, (int) (setting('backup_keep') ?: 14)));
    $auto = array_values(array_filter(backup_list(), fn($b) => $b['auto']));
    foreach (array_slice($auto, $keep) as $b) @unlink(BACKUP_DIR . '/' . $b['name']);
    $all = backup_list();
    foreach (array_slice($all, $keep * 2) as $b) @unlink(BACKUP_DIR . '/' . $b['name']);
}

function backup_due(): bool
{
    if (setting('backup_auto', '1') !== '1') return false;
    $hours = max(6, (int) (setting('backup_every_hours') ?: 24));
    return time() - (int) setting('backup_last', '0') >= $hours * 3600;
}

/** Called on ordinary page loads: if a backup is due, make it after the page has been sent. */
function maybe_auto_backup(): void
{
    if (PHP_SAPI === 'cli' || !is_file(ROOT . '/config.php')) return;
    try {
        if (!backup_due()) return;
        // don't retry a failing backup on every request: at most once an hour
        if (!throttle('backup-try', 1, 3600)) return;
        after_response(function () {
            $GLOBALS['AUDIT_AS_SYSTEM'] = true;
            // earlier automatic backups were logged with the visitor's address — tidy those too
            try { q("UPDATE audit_log SET ip = NULL, user_id = NULL WHERE action IN ('backup_made','backup_failed') AND details LIKE '%automatic%'"); } catch (Throwable $e) {}
            backup_now('auto');
            $GLOBALS['AUDIT_AS_SYSTEM'] = false;
        });
    } catch (Throwable $e) {
        error_log('auto backup: ' . $e->getMessage());
    }
}

/** Secret for cron.php (so only your cron job can trigger it). */
function cron_key(): string
{
    return substr(hash_hmac('sha256', 'cron-backup', secret_key()), 0, 32);
}

function human_bytes(int|float $b): string
{
    foreach (['bytes', 'KB', 'MB', 'GB'] as $i => $u) {
        if ($b < 1024 || $u === 'GB') return ($i ? number_format($b, $b < 10 ? 1 : 0) : (int) $b) . ' ' . $u;
        $b /= 1024;
    }
    return '';
}

/** Streams a zip of the uploads folder (photos, PDFs) to the browser. */
function stream_files_zip(): void
{
    @set_time_limit(600);
    $tmp = backup_dir() . '/.files-' . bin2hex(random_bytes(6)) . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create the zip.');
    $base = ROOT . '/uploads';
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = substr($f->getPathname(), strlen($base) + 1);
        if (preg_match('/_og\.jpg$/', $rel)) continue; // re-made automatically
        $zip->addFile($f->getPathname(), 'uploads/' . str_replace('\\', '/', $rel));
        $zip->setCompressionName('uploads/' . str_replace('\\', '/', $rel), ZipArchive::CM_STORE); // photos are already compressed
    }
    $zip->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="skytydes-files-' . date('Y-m-d') . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: no-store');
    readfile($tmp);
    @unlink($tmp);
}
