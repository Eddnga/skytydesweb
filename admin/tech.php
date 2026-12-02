<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('superadmin');
global $CONFIG;

$checks = tech_checks();
$bad = array_filter($checks, fn($c) => $c['status'] === 'bad');
$warn = array_filter($checks, fn($c) => $c['status'] === 'warn');

// sizes
$dirSize = function (string $d): int {
    $n = 0;
    if (is_dir($d)) foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS)) as $f) if ($f->isFile()) $n += $f->getSize();
    return $n;
};
$uploads = $dirSize(ROOT . '/uploads');
$backups = $dirSize(ROOT . '/storage/backups');
$dbSize = 0;
try {
    if (db_is_sqlite()) $dbSize = (int) @filesize($CONFIG['db']['sqlite'] ?? '');
    else $dbSize = (int) val('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()');
} catch (Throwable $e) {}
$views7 = 0;
try { $views7 = (int) val('SELECT COUNT(*) FROM page_views WHERE created_at >= ?', [date('Y-m-d H:i:s', time() - 7 * 86400)]); } catch (Throwable $e) {}
$recent = rows("SELECT a.*, u.name uname FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
    WHERE a.action IN ('backup_made','backup_failed','db_migrate','db_optimize','db_purge','pretty_check','login_locked','access_denied','csrf_blocked','session_blocked','user_temp_pw','user_send_reset','password_reset_done','invite_accepted')
       OR (a.action = 'update' AND a.entity = 'settings')
    ORDER BY a.id DESC LIMIT 10");

$labels = ['backup_made' => 'Backup made', 'backup_failed' => 'Backup FAILED', 'db_migrate' => 'Database updated', 'db_optimize' => 'Database optimised', 'db_purge' => 'Old data cleared',
    'pretty_check' => 'Clean addresses tested', 'login_locked' => 'Login locked (too many tries)', 'access_denied' => 'Refused access', 'csrf_blocked' => 'Blocked a forged form',
    'session_blocked' => 'Blocked a session from another browser', 'user_temp_pw' => 'Temporary password set', 'user_send_reset' => 'Reset link emailed',
    'password_reset_done' => 'Password reset completed', 'invite_accepted' => 'Invite accepted', 'update' => 'Settings changed'];
admin_header('Technical', 'tech:overview');
?>
<div class="techsum card <?= $bad ? 'bad' : ($warn ? 'warn' : 'ok') ?>">
  <span class="dot"></span>
  <div><b><?= $bad ? count($bad) . ' thing' . (count($bad) > 1 ? 's need' : ' needs') . ' attention' : ($warn ? 'All working — ' . count($warn) . ' suggestion' . (count($warn) > 1 ? 's' : '') : 'Everything looks good') ?></b>
  <span class="muted small">Checked just now · PHP <?= h(PHP_VERSION) ?> · <?= h(php_uname('s')) ?> · <?= db_is_sqlite() ? 'SQLite (local copy)' : 'MySQL' ?> · database v<?= h((string) setting('db_version')) ?></span></div>
</div>

<div class="techgrid">
<?php foreach ($checks as $c): ?>
  <a class="techcard card st-<?= h($c['status']) ?>" href="<?= url('admin/' . $c['page']) ?>">
    <span class="tc-head"><span class="dot"></span><b><?= h($c['title']) ?></b><span class="tc-state"><?= ['ok' => 'OK', 'warn' => 'Check', 'bad' => 'Fix'][$c['status']] ?></span></span>
    <span class="tc-body"><?= h($c['detail']) ?></span>
  </a>
<?php endforeach; ?>
</div>

<div class="stats">
  <div class="stat card"><?= icon('image', 22) ?><b><?= h(human_bytes($uploads)) ?></b><span>Photos &amp; files</span></div>
  <div class="stat card"><?= icon('db', 22) ?><b><?= h(human_bytes($dbSize)) ?></b><span>Database</span></div>
  <div class="stat card"><?= icon('shield', 22) ?><b><?= h(human_bytes($backups)) ?></b><span>Backups on server</span></div>
  <div class="stat card"><?= icon('chart', 22) ?><b><?= number_format($views7) ?></b><span>Page views (7 days)</span></div>
</div>

<div class="cols">
<section class="card toolcard">
  <h2 class="card-title">Tools</h2>
  <div class="toollist">
    <?php foreach (TECH_PAGES as $k => $tp): if ($k === 'overview') continue; ?>
      <a href="<?= url('admin/' . $tp[0]) ?>"><?= icon($tp[2], 18) ?><span><b><?= h($tp[1]) ?></b><small><?= h([
          'health' => 'Speed, security headers, clean addresses, error log, upload limits',
          'backups' => 'Daily database backups, email copies, photos & files zip, restore',
          'mail' => 'The mailbox the site sends from, test email, delivery log',
          'tracking' => 'Google Analytics, Search Console and Bing codes',
          'database' => 'Tables, download a full backup, run updates, clean old data',
          'sections' => 'Create new kinds of content (new menus) without code',
      ][$k] ?? '') ?></small></span></a>
    <?php endforeach; ?>
    <a href="<?= url('admin/activity.php?kind=security') ?>"><?= icon('log', 18) ?><span><b>Security log</b><small>Logins, failed attempts, blocked access, password changes</small></span></a>
    <a href="<?= url('admin/users.php') ?>"><?= icon('users', 18) ?><span><b>Users &amp; access</b><small>Invite people, roles, password resets</small></span></a>
  </div>
</section>
<section class="card table-wrap">
  <div class="card-head"><h2>Recent technical activity</h2><a class="small" href="<?= url('admin/activity.php') ?>">All activity</a></div>
  <?php if (!$recent): ?><p class="empty">Nothing yet.</p><?php else: ?>
  <table class="table compact"><tbody>
  <?php foreach ($recent as $a): $d = json_decode((string) $a['details'], true) ?: []; ?>
    <tr><td class="muted small nowrap"><?= h(fdate($a['created_at'], 'j M, H:i')) ?></td>
    <td><?= h($labels[$a['action']] ?? ucfirst(str_replace('_', ' ', $a['action']))) ?><?= !empty($d['what']) ? ' · <span class="muted">' . h(mb_strimwidth((string) $d['what'], 0, 60, '…')) . '</span>' : (!empty($d['changed']) && is_array($d['changed']) ? ' · <span class="muted">' . h(mb_strimwidth(implode(', ', $d['changed']), 0, 60, '…')) . '</span>' : '') ?></td>
    <td class="muted small"><?= h($a['uname'] ?? 'System') ?></td></tr>
  <?php endforeach; ?></tbody></table><?php endif; ?>
</section>
</div>
<?php admin_footer();
