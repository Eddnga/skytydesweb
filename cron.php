<?php
/**
 * Optional: point a cron job at  https://skytydessafaris.com/cron.php?key=YOUR-KEY  (the key is on Dashboard → Backups).
 * Without cron, backups still run once a day from normal site visits.
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');
if (!hash_equals(cron_key(), (string) ($_GET['key'] ?? '')) || !throttle('cron:' . client_ip(), 12, 3600)) {
    http_response_code(404);
    exit("Not found\n");
}
$nl = nl_tick(true);
if ($nl) echo "Newsletter: {$nl['sent']} sent, {$nl['failed']} failed, {$nl['left']} left\n";
if (!backup_due()) exit("OK — no backup due yet\n");
$GLOBALS['AUDIT_AS_SYSTEM'] = true;
$r = backup_now('auto');
echo $r['ok'] ? "OK — backup {$r['name']} (" . human_bytes($r['size']) . ")" . ($r['emailed'] ? ", {$r['emailed']}" : '') . "\n" : "FAILED — {$r['error']}\n";
