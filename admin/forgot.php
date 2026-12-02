<?php
/**
 * "Forgot password" — self-service only for the super admin (the owner), so the account
 * that manages everyone else can never be locked out. Everyone else asks the super admin.
 */
declare(strict_types=1);
require __DIR__ . '/_init.php';
if (current_user()) redirect('admin/');
header('Cache-Control: no-store');
$sent = false;
if (is_post()) {
    csrf_check();
    $email = strtolower(trim(input('email')));
    $sent = true; // same answer whatever the email, so it can't be used to find accounts
    if (filter_var($email, FILTER_VALIDATE_EMAIL) && throttle('forgot:' . client_ip(), 5, 3600) && throttle('forgot:' . $email, 3, 3600)) {
        $u = row("SELECT * FROM users WHERE email = ? AND active = 1 AND role = 'superadmin'", [$email]);
        if ($u) {
            $err = email_user_link($u, 'reset', 'You');
            audit('password_reset_sent', 'users', (int) $u['id'], ['name' => $u['name'], 'to' => $email, 'by' => 'self (forgot password)'] + ($err ? ['error' => $err] : []));
        } else {
            audit('password_reset_refused', 'users', null, ['email' => $email, 'reason' => 'not the super admin']);
        }
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Forgot password · SkyTydes Dashboard</title>
<link rel="stylesheet" href="<?= asset('css/admin.css') ?>">
<link rel="icon" href="<?= asset('img/favicon-32.png') ?>" type="image/png" sizes="32x32">
</head><body class="auth">
<main class="auth-card">
  <img src="<?= asset('img/logo-color.svg') ?>" alt="SkyTydes Safaris" class="auth-logo">
  <h1>Forgot your password?</h1>
  <?php if ($sent): ?>
    <div class="notice">If that is the super admin’s email, a reset link is on its way (check spam too). The link expires in 24 hours.</div>
    <p class="muted small center">Not the super admin? Ask the super admin to send you a reset link from <b>Users</b>.</p>
    <a class="btn ghost block" href="<?= url('admin/login.php') ?>">Back to login</a>
  <?php else: ?>
    <p class="muted small center"><b>Super admin:</b> enter your email and we’ll send you a reset link.<br><b>Everyone else:</b> ask the super admin to send you one.</p>
    <form method="post" class="form">
      <?= csrf_field() ?>
      <label>Email<input type="email" name="email" required autocomplete="username"></label>
      <button class="btn block">Send reset link</button>
    </form>
    <p class="center small"><a href="<?= url('admin/login.php') ?>">Back to login</a></p>
  <?php endif; ?>
</main>
</body></html>
