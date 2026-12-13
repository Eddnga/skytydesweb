<?php
/**
 * Newsletter sign-up (footer form). Double opt-in: a new address is saved as "pending" and gets a
 * "please confirm" email; it only joins the list when the link in that email is tapped.
 * Bot sign-ups (instant, no JavaScript, honeypot filled, over the limits) get the same friendly
 * message as everyone else but are not saved and get no email.
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
if (!is_post()) redirect('');
csrf_check();
$email = strtolower(trim(mb_substr(input('email'), 0, 190)));
$back = input('back');
$back = (is_string($back) && preg_match('#^[a-z0-9_\-./?=&%]*$#i', $back)) ? $back : '';
$go = fn() => redirect(ltrim($back, '/') . '#join');
$ok = function () use ($go) {
    flash('join_ok', mail_ready() ? 'Nearly there! We\'ve sent you an email — tap the button in it to confirm your subscription.' : "You're in! Look out for our next update.");
    $go();
};

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    flash('join_error', 'Please enter a valid email address.');
    $go();
}

// --- bot checks: fail quietly, so a bot learns nothing ---
$age = nl_form_age((string) ($_POST['ts'] ?? ''));
$why = null;
if (($_POST['company'] ?? '') !== '') $why = 'hidden field filled';
elseif ($age === null) $why = 'no form stamp';
elseif ($age < NL_MIN_SECONDS) $why = 'too fast (' . $age . 's)';
elseif (($_POST['js'] ?? '') !== 'ok-' . substr((string) ($_POST['ts'] ?? ''), 0, 10)) $why = 'no JavaScript';
elseif (!throttle('join:' . client_ip(), 3, 3600)) $why = 'too many from one address';
elseif ((int) val("SELECT COUNT(*) FROM subscribers WHERE status = 'pending' AND created_at >= ?", [date('Y-m-d H:i:s', time() - 3600)]) >= NL_PENDING_HOURLY_CAP) $why = 'hourly limit reached';
if ($why) {
    nl_count_blocked($why);
    $ok();
}

$name = trim(preg_replace('/[^\p{L}\p{M}\s\'\-.]/u', '', mb_substr(input('name'), 0, 60)));
$s = row('SELECT * FROM subscribers WHERE email = ?', [$email]);
if (!$s) {
    insert('subscribers', ['email' => $email, 'name' => $name ?: null, 'ip' => client_ip(), 'created_at' => now(), 'status' => 'pending', 'secs' => min($age, 30000), 'source' => 'website']);
    audit('visitor_subscribe', 'subscribers', null, ['name' => $email, 'what' => 'waiting for confirmation']);
    if (mail_ready()) queue_confirm($email, $name ?: null);
    else q("UPDATE subscribers SET status = 'confirmed', confirmed_at = ? WHERE email = ?", [now(), $email]); // no email set up: nothing to confirm with
} elseif ($s['status'] === 'pending' && (empty($s['confirm_sent_at']) || strtotime((string) $s['confirm_sent_at']) < time() - 86400)) {
    queue_confirm($email, $s['name'] ?: ($name ?: null)); // at most one reminder a day
}
$ok();
