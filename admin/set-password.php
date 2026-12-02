<?php
/** Public page reached from an emailed invite or password-reset link. */
declare(strict_types=1);
require __DIR__ . '/_init.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$t = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$okIp = throttle('setpw:' . client_ip(), 30, 3600);
$u = $okIp ? user_from_link($t) : null;
$error = ''; $done = false;

if ($u && is_post()) {
    csrf_check();
    $new = (string) ($_POST['new'] ?? '');
    if ($p = password_problems($new)) $error = 'Password: ' . $p;
    elseif ($new !== (string) ($_POST['new2'] ?? '')) $error = 'The two passwords do not match.';
    else {
        $kind = (string) $u['token_kind'];
        password_changed((int) $u['id'], password_hash($new, PASSWORD_DEFAULT));
        q('UPDATE users SET active = 1 WHERE id = ?', [$u['id']]);
        q('DELETE FROM login_attempts WHERE email = ?', [strtolower((string) $u['email'])]);
        audit($kind === 'invite' ? 'invite_accepted' : 'password_reset_done', 'users', (int) $u['id'], ['name' => $u['name'], 'email' => $u['email']]);
        $done = $kind;
    }
} elseif (!$u && $t !== '') {
    audit('reset_link_bad', 'users', null, ['reason' => $okIp ? 'wrong, used or expired link' : 'too many tries']);
}
$invite = $u && $u['token_kind'] === 'invite';
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= $invite ? 'Set up your account' : 'Choose a new password' ?> · SkyTydes Dashboard</title>
<link rel="stylesheet" href="<?= asset('css/admin.css') ?>">
<link rel="icon" href="<?= asset('img/favicon-32.png') ?>" type="image/png" sizes="32x32">
</head><body class="auth">
<main class="auth-card">
  <img src="<?= asset('img/logo-color.svg') ?>" alt="SkyTydes Safaris" class="auth-logo">
  <?php if ($done): ?>
    <h1><?= $done === 'invite' ? 'You’re all set' : 'Password changed' ?></h1>
    <div class="notice">Your password has been saved. You can now log in.</div>
    <a class="btn block" href="<?= url('admin/login.php') ?>">Go to login</a>
  <?php elseif (!$u): ?>
    <h1>Link not valid</h1>
    <div class="notice error">This link is wrong, has already been used or has expired.</div>
    <p class="muted small center">Ask the super admin to send you a new <?= $t !== '' ? 'link' : 'invite' ?>.</p>
    <a class="btn ghost block" href="<?= url('admin/login.php') ?>">Back to login</a>
  <?php else: ?>
    <h1><?= $invite ? 'Welcome, ' . h(explode(' ', (string) $u['name'])[0]) : 'Choose a new password' ?></h1>
    <p class="muted center small"><?= h((string) $u['email']) ?><?= $invite ? ' · ' . h(role_label((string) $u['role'])) : '' ?></p>
    <?php if ($error): ?><div class="notice error"><?= h($error) ?></div><?php endif; ?>
    <form method="post" class="form">
      <?= csrf_field() ?><input type="hidden" name="t" value="<?= h($t) ?>">
      <input type="email" name="email" value="<?= h((string) $u['email']) ?>" autocomplete="username" hidden>
      <label><?= $invite ? 'Choose a password' : 'New password' ?><input type="password" name="new" required minlength="10" autocomplete="new-password" autofocus></label>
      <label>Repeat password<input type="password" name="new2" required minlength="10" autocomplete="new-password"></label>
      <p class="hint">At least 10 characters with letters and numbers.</p>
      <button class="btn block"><?= $invite ? 'Create my account' : 'Save new password' ?></button>
    </form>
  <?php endif; ?>
</main>
</body></html>
