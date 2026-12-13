<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('admin');
$id = (int) input('id');
$c = $id ? row('SELECT * FROM campaigns WHERE id = ?', [$id]) : null;
if ($id && !$c) { flash('error', 'That newsletter no longer exists.'); redirect('admin/newsletter.php'); }
$self = 'admin/newsletter.php' . ($c ? '?id=' . (int) $c['id'] : '');
$confirmed = (int) val("SELECT COUNT(*) FROM subscribers WHERE status = 'confirmed'");

// ---------- preview (opens in a new tab) ----------
if ($c && input('preview') === '1') {
    [, $html] = nl_render($c, (string) $me['email'], (string) $me['name']);
    header("Content-Security-Policy: default-src 'none'; img-src * data:; style-src 'unsafe-inline'; frame-ancestors 'self'", true);
    echo $html;
    exit;
}

if (is_post()) {
    csrf_check();
    $do = (string) input('do');
    $editable = !$c || $c['status'] === 'draft';

    if (in_array($do, ['save', 'test', 'send'], true) && $editable && isset($_POST['subject'])) {
        $url = trim((string) input('button_url'));
        if ($url !== '' && !preg_match('#^https?://#i', $url)) $url = abs_url(ltrim($url, '/'));
        $data = [
            'subject' => mb_substr(trim((string) input('subject')), 0, 200),
            'preheader' => mb_substr(trim((string) input('preheader')), 0, 200) ?: null,
            'heading' => mb_substr(trim((string) input('heading')), 0, 200) ?: null,
            'body' => (string) ($_POST['body'] ?? ''),
            'button_label' => mb_substr(trim((string) input('button_label')), 0, 80) ?: null,
            'button_url' => $url ? mb_substr($url, 0, 500) : null,
            'updated_at' => now(),
        ];
        if ($data['subject'] === '') { flash('error', 'Give the newsletter a subject line.'); redirect($self); }
        if (!empty($_FILES['image']['name'])) {
            try { $data['image'] = store_image($_FILES['image']); } catch (Throwable $e) { flash('error', $e->getMessage()); }
        } elseif (input('remove_image') === '1') {
            $data['image'] = null;
        }
        if ($c) {
            $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($data)));
            q("UPDATE campaigns SET $sets WHERE id = ?", array_merge(array_values($data), [$c['id']]));
            $cid = (int) $c['id'];
        } else {
            $cid = insert('campaigns', $data + ['status' => 'draft', 'created_by' => (int) $me['id'], 'created_at' => now()]);
            audit('create', 'campaigns', $cid, ['name' => $data['subject']]);
        }
        $c = row('SELECT * FROM campaigns WHERE id = ?', [$cid]);
        $self = 'admin/newsletter.php?id=' . $cid;
        if ($do === 'save') flash('ok', 'Draft saved.');
    }

    if ($do === 'test' && $c) {
        $to = strtolower(trim((string) input('test_to')));
        if (!mail_ready()) flash('error', 'Set up the mail server first (Technical → Mail server).');
        elseif (!filter_var($to, FILTER_VALIDATE_EMAIL)) flash('error', 'Enter a valid email address to send the test to.');
        else {
            [$s, $h, $t] = nl_render($c, $to, (string) $me['name']);
            $err = send_mail($to, '[Test] ' . $s, $h, $t, 'test', null, true);
            audit('email_test', 'campaigns', (int) $c['id'], ['to' => $to, 'result' => $err ? 'failed' : 'sent']);
            $err ? flash('error', 'Test failed: ' . $err) : flash('ok', "Test sent to $to. Check how it looks before sending to everyone (and the spam folder if it doesn't arrive).");
        }
    }

    if ($do === 'send' && $c && $c['status'] === 'draft') {
        if (!mail_ready()) flash('error', 'Set up the mail server first (Technical → Mail server).');
        elseif ((int) setting('nl_active', '0')) flash('error', 'Another newsletter is still sending. Wait for it to finish.');
        elseif (!$confirmed) flash('error', 'There are no confirmed subscribers yet.');
        elseif (input('sure') !== 'yes') flash('error', 'Tick the box to confirm you checked the test email.');
        else {
            $n = nl_start((int) $c['id']);
            audit('send', 'campaigns', (int) $c['id'], ['name' => $c['subject'], 'what' => "newsletter to $n subscribers"]);
            nl_tick(true);
            flash('ok', "Sending to $n subscribers in small batches. You can leave this page — it carries on by itself.");
        }
    }

    if ($do === 'pause' && $c && $c['status'] === 'sending') {
        q("UPDATE campaigns SET status = 'paused', updated_at = ? WHERE id = ?", [now(), $c['id']]);
        set_setting('nl_active', '0');
        audit('update', 'campaigns', (int) $c['id'], ['name' => $c['subject'], 'what' => 'paused']);
        flash('ok', 'Paused. Nobody else gets it until you resume.');
    }
    if ($do === 'resume' && $c && $c['status'] === 'paused') {
        if ((int) setting('nl_active', '0')) flash('error', 'Another newsletter is still sending.');
        else {
            q("UPDATE campaigns SET status = 'sending', updated_at = ? WHERE id = ?", [now(), $c['id']]);
            set_setting('nl_active', (string) $c['id']);
            nl_tick(true);
            flash('ok', 'Resumed.');
        }
    }
    if ($do === 'nudge' && $c && $c['status'] === 'sending') nl_tick(true);
    if ($do === 'retry' && $c && in_array($c['status'], ['sent', 'paused'], true) && !(int) setting('nl_active', '0')) {
        $n = (int) val("SELECT COUNT(*) FROM campaign_sends WHERE campaign_id = ? AND status = 'failed'", [$c['id']]);
        if ($n) {
            q("UPDATE campaign_sends SET status = 'queued', error = NULL WHERE campaign_id = ? AND status = 'failed'", [$c['id']]);
            q("UPDATE campaigns SET status = 'sending', finished_at = NULL WHERE id = ?", [$c['id']]);
            set_setting('nl_active', (string) $c['id']);
            flash('ok', "Trying the $n failed addresses again.");
        }
    }
    if ($do === 'copy' && $c) {
        $new = insert('campaigns', ['subject' => $c['subject'], 'preheader' => $c['preheader'], 'heading' => $c['heading'], 'body' => $c['body'], 'image' => $c['image'], 'button_label' => $c['button_label'], 'button_url' => $c['button_url'], 'status' => 'draft', 'created_by' => (int) $me['id'], 'created_at' => now()]);
        flash('ok', 'Copied into a new draft.');
        redirect('admin/newsletter.php?id=' . $new);
    }
    if ($do === 'delete' && $c) {
        require_delete($self);
        if ($c['status'] === 'sending') { flash('error', 'Pause it first.'); redirect($self); }
        q('DELETE FROM campaign_sends WHERE campaign_id = ?', [$c['id']]);
        q('DELETE FROM campaigns WHERE id = ?', [$c['id']]);
        audit('delete', 'campaigns', (int) $c['id'], ['name' => $c['subject'], 'type' => 'newsletter']);
        flash('ok', 'Newsletter deleted.');
        redirect('admin/newsletter.php');
    }
    redirect($self);
}

$status = ['draft' => 'Draft', 'sending' => 'Sending', 'paused' => 'Paused', 'sent' => 'Sent'];
$pillClass = ['draft' => 'st-draft', 'sending' => 'st-sent', 'paused' => 'st-accepted', 'sent' => 'st-paid'];

// ================= list =================
if (!$c && input('new') !== '1') {
    $list = rows('SELECT * FROM campaigns ORDER BY id DESC LIMIT 100');
    admin_header('Newsletters', 'newsletter');
    ?>
<div class="stats">
  <div class="stat card"><?= icon('users', 22) ?><b><?= $confirmed ?></b><span>Confirmed subscribers</span></div>
  <div class="stat card"><?= icon('send', 22) ?><b><?= (int) val("SELECT COUNT(*) FROM campaigns WHERE status = 'sent'") ?></b><span>Newsletters sent</span></div>
  <div class="stat card"><?= icon('mail', 22) ?><b><?= nl_batch_size() ?> / min</b><span>Sending speed (max <?= nl_hourly_cap() ?> an hour)</span></div>
</div>
<div class="toolbar">
  <p class="muted" style="margin:0">Write a branded email, send yourself a test, then send it to everyone who confirmed their subscription.</p>
  <a class="btn" href="<?= url('admin/newsletter.php?new=1') ?>"><?= icon('plus', 18) ?> New newsletter</a>
</div>
<div class="card table-wrap">
<?php if (!$list): ?><p class="empty">No newsletters yet. Click “New newsletter” to write your first one.</p><?php else: ?>
<table class="table"><thead><tr><th>Subject</th><th>Status</th><th>Delivered</th><th>Date</th></tr></thead><tbody>
<?php foreach ($list as $r): ?>
  <tr>
    <td data-l="Subject"><a href="<?= url('admin/newsletter.php?id=' . (int) $r['id']) ?>"><strong><?= h($r['subject']) ?></strong></a></td>
    <td data-l="Status"><span class="pill <?= $pillClass[$r['status']] ?? '' ?>"><?= $status[$r['status']] ?? h($r['status']) ?></span></td>
    <td data-l="Delivered"><?= $r['status'] === 'draft' ? '<span class="muted">—</span>' : (int) $r['sent'] . ' of ' . (int) $r['total'] . ($r['failed'] ? ' <span class="muted small">(' . (int) $r['failed'] . ' failed)</span>' : '') ?></td>
    <td data-l="Date" class="muted small"><?= h(fdate($r['finished_at'] ?: ($r['started_at'] ?: ($r['updated_at'] ?: $r['created_at'])), 'j M Y, H:i')) ?></td>
  </tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
</div>
<?php
    admin_footer();
    exit;
}

// ================= edit / progress =================
$draft = !$c || $c['status'] === 'draft';
$v = fn(string $k) => $c[$k] ?? '';
admin_header($c ? 'Newsletter' : 'New newsletter', 'newsletter');
?>
<p><a href="<?= url('admin/newsletter.php') ?>" class="muted small">← All newsletters</a></p>

<?php if ($c && !$draft):
    $left = (int) val("SELECT COUNT(*) FROM campaign_sends WHERE campaign_id = ? AND status = 'queued'", [$c['id']]);
    $done = (int) $c['sent'] + (int) $c['failed'];
    $pct = $c['total'] ? (int) round(100 * ($c['total'] - $left) / $c['total']) : 100;
    
    $fails = rows("SELECT email, error FROM campaign_sends WHERE campaign_id = ? AND status = 'failed' ORDER BY id LIMIT 30", [$c['id']]);
?>
<div class="card" style="padding:22px" <?= $c['status'] === 'sending' ? 'data-nl-progress' : '' ?>>
  <div class="card-head"><h2 style="margin:0"><?= h($c['subject']) ?></h2><span class="pill <?= $pillClass[$c['status']] ?>"><?= $status[$c['status']] ?></span></div>
  <div class="nl-progress" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100"><i style="width:<?= $pct ?>%"></i></div>
  <p style="margin:0"><strong><?= (int) $c['sent'] ?></strong> delivered of <?= (int) $c['total'] ?><?= $c['failed'] ? ' · <strong>' . (int) $c['failed'] . '</strong> failed' : '' ?><?= $left ? ' · ' . $left . ' still to go (about ' . nl_eta($left) . ')' : '' ?></p>
  <p class="muted small">Started <?= h(fdate($c['started_at'], 'j M Y, H:i')) ?><?= $c['finished_at'] ? ' · finished ' . h(fdate($c['finished_at'], 'j M Y, H:i')) : '' ?>. <?= $c['status'] === 'sending' ? 'Batches of ' . nl_batch_size() . ' go out about once a minute while people visit the site (or every time your cron job runs). This page refreshes itself.' : '' ?></p>
  <div class="actions">
    <a class="btn ghost sm" href="<?= url($self . '&preview=1') ?>" target="_blank" rel="noopener"><?= icon('eye', 16) ?> View the email</a>
    <?php if ($c['status'] === 'sending'): ?>
      <form method="post" class="inline"><?= csrf_field() ?><button class="btn sm" name="do" value="nudge">Send next batch now</button></form>
      <form method="post" class="inline"><?= csrf_field() ?><button class="btn ghost sm" name="do" value="pause">Pause</button></form>
    <?php elseif ($c['status'] === 'paused'): ?>
      <form method="post" class="inline"><?= csrf_field() ?><button class="btn sm" name="do" value="resume">Resume sending</button></form>
    <?php endif; ?>
    <?php if ($c['failed'] && in_array($c['status'], ['sent', 'paused'], true)): ?>
      <form method="post" class="inline"><?= csrf_field() ?><button class="btn ghost sm" name="do" value="retry">Retry failed (<?= (int) $c['failed'] ?>)</button></form>
    <?php endif; ?>
    <form method="post" class="inline"><?= csrf_field() ?><button class="btn ghost sm" name="do" value="copy">Copy into a new draft</button></form>
    <?php if (can_delete() && $c['status'] !== 'sending'): ?>
      <form method="post" class="inline" data-confirm="Delete this newsletter and its sending record?"><?= csrf_field() ?><button class="btn ghost sm danger" name="do" value="delete"><?= icon('trash', 16) ?> Delete</button></form>
    <?php endif; ?>
  </div>
  <?php if ($fails): ?>
  <details style="margin-top:14px"><summary class="small">Addresses that failed</summary>
    <ul class="small muted"><?php foreach ($fails as $f): ?><li><?= h($f['email']) ?> — <?= h($f['error']) ?></li><?php endforeach; ?></ul>
  </details>
  <?php endif; ?>
</div>

<?php else: ?>
<form method="post" enctype="multipart/form-data" class="nl-grid">
  <?= csrf_field() ?>
  <div class="card form" style="padding:22px">
    <label>Subject line <span class="muted small">— what people see in their inbox</span>
      <input name="subject" maxlength="200" required value="<?= h($v('subject')) ?>" placeholder="e.g. Migration season is here — 3 trips we love"></label>
    <label>Preview text <span class="muted small">— the grey line after the subject (optional)</span>
      <input name="preheader" maxlength="200" value="<?= h($v('preheader')) ?>" placeholder="e.g. Dates, prices and a special offer for December"></label>
    <label>Heading inside the email <span class="muted small">— leave empty to repeat the subject</span>
      <input name="heading" maxlength="200" value="<?= h($v('heading')) ?>" placeholder="Hi {first_name}, the herds are crossing!"></label>
    <label>Picture at the top (optional)
      <input type="file" name="image" accept="image/jpeg,image/png,image/webp" id="nlImage"></label>
    <?php if ($v('image')): ?>
      <div style="display:flex;gap:12px;align-items:center;margin:-4px 0 12px">
        <img src="<?= h(upload_url($v('image'), 'sm')) ?>" alt="" style="width:140px;border-radius:8px">
        <label class="check"><input type="checkbox" name="remove_image" value="1"> Remove picture</label>
      </div>
    <?php endif; ?>
    <label>Message
      <textarea name="body" rows="14" class="rich" data-rich><?= h(editor_value((string) $v('body'))) ?></textarea></label>
    <p class="muted small" style="margin-top:-6px">You can use <code>{first_name}</code> and it becomes each subscriber's first name (or “there” if they didn't give one).</p>
    <div class="grid2">
      <label>Button text (optional)<input name="button_label" maxlength="80" value="<?= h($v('button_label')) ?>" placeholder="See the trips"></label>
      <label>Button link<input name="button_url" maxlength="500" value="<?= h($v('button_url')) ?>" placeholder="<?= h(abs_url('safaris')) ?>"></label>
    </div>
    <div class="actions">
      <button class="btn" name="do" value="save"><?= icon('check', 18) ?> Save draft</button>
      <?php if ($c): ?><a class="btn ghost" href="<?= url($self . '&preview=1') ?>" target="_blank" rel="noopener"><?= icon('eye', 18) ?> Preview</a><?php endif; ?>
    </div>
  </div>

  <div style="display:grid;gap:20px">
    <div class="card form" style="padding:22px">
      <h3 style="margin-top:0">1. Send yourself a test</h3>
      <p class="muted small">Check it on your phone, the pictures and the button link.</p>
      <label>Send the test to<input type="email" name="test_to" value="<?= h((string) $me['email']) ?>"></label>
      <button class="btn ghost" name="do" value="test"><?= icon('send', 18) ?> Save &amp; send test</button>
    </div>
    <div class="card form" style="padding:22px">
      <h3 style="margin-top:0">2. Send to subscribers</h3>
      <p>Goes to <strong><?= $confirmed ?></strong> confirmed subscriber<?= $confirmed === 1 ? '' : 's' ?>, in batches of <?= nl_batch_size() ?> a minute (at most <?= nl_hourly_cap() ?> an hour) so your emails don't get flagged as spam.
        <?php if ($confirmed): ?>Takes about <?= nl_eta($confirmed) ?>.<?php endif; ?></p>
      <p class="muted small">Every email has an unsubscribe link. People who unsubscribe while it's sending are skipped.</p>
      <label class="check"><input type="checkbox" name="sure" value="yes"> I've checked the test email</label>
      <button class="btn" name="do" value="send" <?= $confirmed ? '' : 'disabled' ?> data-confirm="Send this newsletter to <?= $confirmed ?> people? This can't be undone."><?= icon('send', 18) ?> Save &amp; send to <?= $confirmed ?></button>
      <?php if (!$confirmed): ?><p class="muted small">Nobody has confirmed yet. See <a href="<?= url('admin/subscribers.php') ?>">Subscribers</a>.</p><?php endif; ?>
    </div>
    <?php if ($c && can_delete()): ?>
    <p><button class="btn ghost sm danger" name="do" value="delete" formnovalidate data-confirm="Delete this draft?"><?= icon('trash', 16) ?> Delete draft</button></p>
    <?php endif; ?>
  </div>
</form>
<?php endif; ?>
<?php admin_footer();
