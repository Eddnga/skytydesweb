<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('superadmin'); // only the super admin can change where the site's email goes out from

if (is_post()) {
    csrf_check();
    $do = input('do');
    if ($do === 'server') {
        $host = strtolower(trim(input('smtp_host')));
        $port = (int) input('smtp_port');
        $secure = in_array(input('smtp_secure'), ['ssl', 'tls'], true) ? input('smtp_secure') : 'ssl';
        $from = strtolower(trim(input('mail_from_email')));
        $reply = strtolower(trim(input('mail_reply_to')));
        if ($host !== '' && !preg_match('/^[a-z0-9.-]+$/', $host)) flash('error', 'The mail server name looks wrong (e.g. mail.skytydessafaris.com).');
        elseif ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) flash('error', 'The "send from" address is not a valid email.');
        elseif ($reply !== '' && !filter_var($reply, FILTER_VALIDATE_EMAIL)) flash('error', 'The reply-to address is not a valid email.');
        else {
            set_setting('smtp_host', $host);
            set_setting('smtp_port', (string) ($port > 0 && $port < 65536 ? $port : ($secure === 'ssl' ? 465 : 587)));
            set_setting('smtp_secure', $secure);
            set_setting('smtp_user', mb_substr(trim(input('smtp_user')), 0, 190));
            $pass = (string) ($_POST['smtp_pass'] ?? '');
            if ($pass !== '') set_setting('smtp_pass', encrypt_secret($pass));
            set_setting('mail_from_email', $from);
            set_setting('mail_from_name', mb_substr(trim(input('mail_from_name')), 0, 80));
            set_setting('mail_reply_to', $reply);
            audit('update', 'settings', null, ['changed' => ['mail server' . ($pass !== '' ? ' (password changed)' : '')]]);
            flash('ok', 'Mail server saved. Send yourself a test email to check it works.');
        }
    }

    if ($do === 'test') {
        $to = strtolower(trim(input('test_to')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) flash('error', 'Enter a valid email address.');
        else {
            $site = setting('site_name', 'SkyTydes Safaris');
            $err = send_mail($to, "[Test] $site mail server", system_email_html('Mail server test', '<p>This test email from <strong>' . h($site) . '</strong> arrived, so the mail server is working.</p><p>Sent ' . h(date('j M Y, H:i')) . '.</p>'), '', 'test', null, false);
            audit('email_test', 'settings', null, ['to' => $to, 'result' => $err ? 'failed' : 'sent']);
            $err ? flash('error', 'Test email failed: ' . $err) : flash('ok', "Test email sent to $to. If it isn't in the inbox within a minute, check the spam folder.");
        }
    }
    redirect('admin/mail-server.php');
}
$ready = mail_ready();
$sent7 = (int) val("SELECT COUNT(*) FROM email_log WHERE status = 'sent' AND created_at >= ?", [date('Y-m-d H:i:s', time() - 7 * 86400)]);
$failed7 = (int) val("SELECT COUNT(*) FROM email_log WHERE status = 'failed' AND created_at >= ?", [date('Y-m-d H:i:s', time() - 7 * 86400)]);
$log = rows('SELECT * FROM email_log ORDER BY id DESC LIMIT 50');
admin_header('Mail server', 'tech:mail');
?>
<div class="stats">
  <div class="stat card <?= $ready ? '' : 'hl' ?>"><?= icon('send', 22) ?><b><?= $ready ? 'Connected' : 'Not set up' ?></b><span>Mail server</span></div>
  <div class="stat card"><?= icon('mail', 22) ?><b><?= $sent7 ?></b><span>Sent (7 days)</span></div>
  <div class="stat card"><?= icon('x', 22) ?><b><?= $failed7 ?></b><span>Failed (7 days)</span></div>
</div>
<div class="cols wide-first">
  <section class="card">
    <div class="card-head"><h2>Mail server</h2></div>
    <p class="muted small">Use the mailbox you created in MyPanel → <b>Emails</b> (for example info@skytydessafaris.com). The server name and port are in that mailbox's <b>email client / SMTP settings</b>.</p>
    <form method="post" class="form" autocomplete="off" >
      <?= csrf_field() ?><input type="hidden" name="do" value="server">
      <label>Mail server (SMTP host)<input name="smtp_host" value="<?= h(setting('smtp_host')) ?>" placeholder="e.g. mail.skytydessafaris.com"></label>
      <div class="grid2">
        <label>Security<select name="smtp_secure"><option value="ssl" <?= setting('smtp_secure') !== 'tls' ? 'selected' : '' ?>>SSL (port 465)</option><option value="tls" <?= setting('smtp_secure') === 'tls' ? 'selected' : '' ?>>STARTTLS (port 587)</option></select></label>
        <label>Port<input name="smtp_port" inputmode="numeric" value="<?= h(setting('smtp_port') ?: '465') ?>"></label>
      </div>
      <label>Username <span class="opt">(usually the full email address)</span><input name="smtp_user" value="<?= h(setting('smtp_user')) ?>" placeholder="info@skytydessafaris.com" autocomplete="off"></label>
      <label>Password<input type="password" name="smtp_pass" placeholder="<?= setting('smtp_pass') !== '' ? '•••••••• saved — leave empty to keep' : 'Mailbox password' ?>" autocomplete="new-password"></label>
      <div class="grid2">
        <label>Send from (email)<input name="mail_from_email" value="<?= h(setting('mail_from_email')) ?>" placeholder="info@skytydessafaris.com"></label>
        <label>Send from (name)<input name="mail_from_name" value="<?= h(setting('mail_from_name') ?: 'SkyTydes Safaris') ?>"></label>
      </div>
      <label>Replies go to <span class="opt">(optional)</span><input name="mail_reply_to" value="<?= h(setting('mail_reply_to')) ?>" placeholder="Same as send-from"></label>
      <button class="btn"><?= icon('check', 18) ?> Save mail server</button>
      <p class="hint">The password is stored encrypted. "Send from" should be the same mailbox you log in with, so emails don't land in spam.</p>
    </form>
  </section>
<section class="card">
  <div class="card-head"><h2>Send a test</h2></div>
  <form method="post" class="form">
    <?= csrf_field() ?><input type="hidden" name="do" value="test">
    <label>Send a test email to<input type="email" name="test_to" value="<?= h($me['email']) ?>" required></label>
    <button class="btn" <?= $ready ? '' : 'disabled' ?>><?= icon('send', 18) ?> Send test</button>
    <p class="hint">The wording of the emails (welcome, quotes, invoices…) is edited in <a href="<?= url('admin/email.php') ?>">Emails</a>.</p>
  </form>
</section>
</div>
<section class="card table-wrap">
  <div class="card-head"><h2>Delivery log</h2><span class="muted small">Last 50</span></div>
  <?php if (!$log): ?><p class="empty">No emails sent yet.</p><?php else: ?>
  <table class="table"><thead><tr><th>When</th><th>To</th><th>Subject</th><th>Type</th><th>Result</th></tr></thead><tbody>
  <?php foreach ($log as $l): ?><tr><td data-l="When" class="nowrap"><?= h(fdate($l['created_at'], 'j M, H:i')) ?></td><td data-l="To"><?= h($l['to_email']) ?></td><td data-l="Subject"><?= h(mb_strimwidth((string) $l['subject'], 0, 70, '…')) ?></td>
    <td data-l="Type" class="muted small"><?= h((string) $l['template']) ?></td>
    <td data-l="Result"><?= $l['status'] === 'sent' ? '<span class="pill ok">Sent</span>' : '<span class="pill warn" title="' . h((string) $l['error']) . '">Failed</span><br><span class="small muted">' . h(mb_strimwidth((string) $l['error'], 0, 80, '…')) . '</span>' ?></td></tr>
  <?php endforeach; ?></tbody></table><?php endif; ?>
</section>
<?php admin_footer();
