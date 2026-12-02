<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_login();

if (is_post()) {
    csrf_check();
    $full = row('SELECT * FROM users WHERE id = ?', [$me['id']]);
    $cur = (string) ($_POST['current'] ?? '');
    $new = (string) ($_POST['new'] ?? '');
    if (!password_verify($cur, $full['password_hash'])) flash('error', 'Your current password is not correct.');
    elseif ($p = password_problems($new)) flash('error', 'New password: ' . $p);
    elseif ($new !== (string) ($_POST['new2'] ?? '')) flash('error', 'The new passwords do not match.');
    else {
        if (password_verify($new, $full['password_hash'])) { flash('error', 'Choose a password different from the current one.'); redirect('admin/account.php'); }
        q('UPDATE users SET name = ? WHERE id = ?', [mb_substr(input('name') ?: $me['name'], 0, 120), $me['id']]);
        session_regenerate_id(true);
        password_changed((int) $me['id'], password_hash($new, PASSWORD_DEFAULT)); // signs out other devices, keeps this one
        audit('password_change', 'users', (int) $me['id']);
        flash('ok', 'Password changed. Any other devices logged in to your account have been signed out.');
        if (!empty($me['must_change_pw'])) redirect('admin/');
    }
    redirect('admin/account.php');
}
admin_header('My account', 'account');
?>
<?php if (!empty($me['must_change_pw'])): ?><div class="notice">The super admin gave you a temporary password. Enter it as your <b>current password</b>, then choose your own.</div><?php endif; ?>
<section class="card edit narrow">
  <p><strong><?= h($me['name']) ?></strong><br><span class="muted"><?= h($me['email']) ?> · <?= h(role_label($me['role'])) ?></span></p>
  <form method="post" class="form">
    <?= csrf_field() ?>
    <label>Display name<input name="name" value="<?= h($me['name']) ?>" maxlength="120"></label>
    <label>Current password<input type="password" name="current" required autocomplete="current-password"></label>
    <label>New password<input type="password" name="new" required minlength="10" autocomplete="new-password"></label>
    <label>Repeat new password<input type="password" name="new2" required minlength="10" autocomplete="new-password"></label>
    <p class="hint">At least 10 characters with letters and numbers. You stay logged in here; other devices are signed out.</p>
    <button class="btn">Change password</button>
  </form>
</section>
<?php admin_footer();
