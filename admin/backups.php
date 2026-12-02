<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('superadmin');

if (is_post()) {
    csrf_check();
    $do = input('do');
    if ($do === 'settings') {
        $email = strtolower(trim(input('backup_email')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'The backup email address is not valid.');
            redirect('admin/backups.php');
        }
        set_setting('backup_auto', input('backup_auto') === '1' ? '1' : '0');
        set_setting('backup_email', $email);
        set_setting('backup_email_on', input('backup_email_on') === '1' ? '1' : '0');
        set_setting('backup_keep', (string) max(3, min(90, (int) input('backup_keep') ?: 14)));
        audit('update', 'settings', null, ['name' => 'Backup settings', 'type' => 'settings']);
        flash('ok', 'Backup settings saved.');
    }
    if ($do === 'now') {
        $r = backup_now('manual', input('email') === '1');
        if ($r['ok']) flash('ok', 'Backup made: ' . $r['name'] . ' (' . human_bytes($r['size']) . ')' . ($r['emailed'] ? ' — ' . $r['emailed'] : '') . '.');
        else flash('error', 'Backup failed: ' . $r['error']);
    }
    if ($do === 'email') {
        $to = trim((string) setting('backup_email'));
        $st = $to ? backup_email((string) input('name'), $to) : 'Add a backup email address first.';
        flash(str_starts_with($st, 'sent') || str_starts_with($st, 'notice') ? 'ok' : 'error', ucfirst($st) . '.');
    }
    if ($do === 'delete') {
        require_delete('admin/backups.php');
        if ($p = backup_path((string) input('name'))) {
            @unlink($p);
            audit('delete', 'database', null, ['name' => basename($p), 'type' => 'backup']);
            flash('ok', 'Backup deleted.');
        }
    }
    if ($do === 'files') {
        audit('backup_files', 'database', null, ['what' => 'photos & files (zip)']);
        try { stream_files_zip(); exit; } catch (Throwable $e) { flash('error', 'Could not make the zip: ' . $e->getMessage()); }
    }
    redirect('admin/backups.php');
}
if (input('download') !== '') {
    $p = backup_path(input('download'));
    if (!$p) redirect('admin/backups.php');
    audit('backup_download', 'database', null, ['what' => basename($p)]);
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . basename($p) . '"');
    header('Content-Length: ' . filesize($p));
    header('Cache-Control: no-store');
    readfile($p);
    exit;
}

$list = backup_list();
$last = (int) setting('backup_last', '0');
$ageH = $last ? (time() - $last) / 3600 : null;
$err = (string) setting('backup_last_error');
$uploadsSize = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT . '/uploads', FilesystemIterator::SKIP_DOTS)) as $f) if ($f->isFile()) $uploadsSize += $f->getSize();
admin_header('Backups', 'tech:backups');
?>
<div class="cols backups">
<section class="card">
  <h2 class="card-title">Status</h2>
  <div class="pad">
  <?php if ($ageH === null): ?><div class="notice error">No backup has been made yet. Click <b>Back up now</b>.</div>
  <?php elseif ($ageH > 48): ?><div class="notice error">The last backup is <?= (int) round($ageH / 24) ?> days old. Check the settings below, or click <b>Back up now</b>.</div>
  <?php else: ?><div class="notice">Last backup <?= h(fdate(date('Y-m-d H:i:s', $last), 'j M Y, H:i')) ?> (<?= $ageH < 1 ? 'under an hour ago' : (int) round($ageH) . ' h ago' ?>).</div><?php endif; ?>
  <?php if ($err): ?><div class="notice error">Last problem: <?= h($err) ?></div><?php endif; ?>
  <ul class="checks">
    <li><?= setting('backup_auto', '1') === '1' ? '✓ Automatic daily backup is on' : '✗ Automatic backup is off' ?></li>
    <li><?= setting('backup_email') && setting('backup_email_on', '1') === '1' ? '✓ A copy is emailed to ' . h((string) setting('backup_email')) : '✗ No copy is emailed — if the server is lost, these backups go with it' ?></li>
    <li>✓ Keeping the newest <?= (int) (setting('backup_keep') ?: 14) ?> automatic backups on the server</li>
  </ul>
  <div class="actions">
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="now"><input type="hidden" name="email" value="1"><button class="btn"><?= icon('db', 18) ?> Back up now</button></form>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="files"><button class="btn ghost"><?= icon('image', 18) ?> Download photos &amp; files (<?= h(human_bytes($uploadsSize)) ?>)</button></form>
  </div>
  <p class="hint">The database backup holds bookings, clients, quotes, invoices, payments, users, settings and all site text. Photos and PDFs are separate — download them every month or so and keep them on your computer or Google Drive.</p>
  </div>
</section>

<section class="card">
  <h2 class="card-title">Settings</h2>
  <form method="post" class="form pad">
    <?= csrf_field() ?><input type="hidden" name="do" value="settings">
    <label class="check"><input type="checkbox" name="backup_auto" value="1" <?= setting('backup_auto', '1') === '1' ? 'checked' : '' ?>> Back up the database automatically every day</label>
    <label>Email a copy to<input type="email" name="backup_email" value="<?= h((string) setting('backup_email')) ?>" placeholder="e.g. backups@yourcompany.com or a Gmail address"></label>
    <label class="check"><input type="checkbox" name="backup_email_on" value="1" <?= setting('backup_email_on', '1') === '1' ? 'checked' : '' ?>> Email each backup (recommended — keeps a copy off the server)</label>
    <label>Backups to keep on the server<input type="number" name="backup_keep" min="3" max="90" value="<?= (int) (setting('backup_keep') ?: 14) ?>"></label>
    <p class="hint">Tip: use an address that is <b>not</b> on this hosting (e.g. Gmail), and make a filter that labels these emails “Backups”.</p>
    <button class="btn"><?= icon('check', 18) ?> Save</button>
  </form>
</section>
</div>

<section class="card table-wrap">
  <div class="card-head"><h2>Backups on the server</h2><span class="muted small"><?= count($list) ?> file<?= count($list) === 1 ? '' : 's' ?></span></div>
  <?php if (!$list): ?><p class="empty">None yet.</p><?php else: ?>
  <table class="table"><thead><tr><th>Made</th><th>Type</th><th class="right">Size</th><th></th></tr></thead><tbody>
  <?php foreach ($list as $b): ?><tr>
    <td data-l="Made"><?= h(date('j M Y, H:i', $b['time'])) ?></td>
    <td data-l="Type"><?= $b['auto'] ? '<span class="pill">Automatic</span>' : '<span class="pill st-quoted">Manual</span>' ?></td>
    <td data-l="Size" class="right"><?= h(human_bytes($b['size'])) ?></td>
    <td class="right nowrap"><a class="btn ghost sm" href="<?= url('admin/backups.php?download=' . rawurlencode($b['name'])) ?>">Download</a>
      <?php if (setting('backup_email')): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="email"><input type="hidden" name="name" value="<?= h($b['name']) ?>"><button class="btn ghost sm">Email</button></form><?php endif; ?>
      <form method="post" class="inline" data-confirm="Delete this backup file?"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="name" value="<?= h($b['name']) ?>"><button class="ib danger" title="Delete"><?= icon('trash', 18) ?></button></form></td>
  </tr><?php endforeach; ?>
  </tbody></table><?php endif; ?>
</section>

<details class="card pad howto">
  <summary><b>How to restore a backup</b></summary>
  <ol>
    <li>Download the backup you want (or take it from the backup email).</li>
    <li>In your hosting panel open <b>phpMyAdmin</b> and click the SkyTydes database on the left.</li>
    <li>Click <b>Import</b>, choose the <code>.sql.gz</code> file (no need to unzip) and click <b>Import / Go</b>.</li>
    <li>For photos, upload the <code>uploads</code> folder from the files zip back into <code>public_html</code>.</li>
  </ol>
  <p class="hint">Optional: if your hosting panel has scheduled tasks (cron), set one to open<br><code class="wrap"><?= h(abs_url('cron.php?key=' . cron_key())) ?></code><br>once a day. Without it, backups still run daily from normal site visits.</p>
</details>
<?php admin_footer();
