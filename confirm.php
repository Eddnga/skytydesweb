<?php
/** The link in the "please confirm" email: joins the list, then sends the welcome email. */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');
$email = strtolower((string) ($_GET['e'] ?? ''));
$valid = filter_var($email, FILTER_VALIDATE_EMAIL) && hash_equals(nl_token($email), (string) ($_GET['t'] ?? ''));
$s = $valid ? row('SELECT * FROM subscribers WHERE email = ?', [$email]) : null;
$state = 'bad';
if ($s && $s['status'] === 'confirmed') $state = 'already';
elseif ($s) {
    q("UPDATE subscribers SET status = 'confirmed', confirmed_at = ? WHERE id = ?", [now(), $s['id']]);
    audit('visitor_confirm', 'subscribers', (int) $s['id'], ['name' => $email]);
    if (empty($s['welcomed_at'])) queue_welcome($email, $s['name'] ?: null);
    $state = 'ok';
} elseif ($valid) $state = 'gone';
site_header('Newsletter', ['desc' => 'Confirm your SkyTydes Safaris newsletter subscription.']);
page_hero('Newsletter', 'SkyTydes Safaris');
?>
<section class="sec"><div class="wrap narrow" style="text-align:center">
<?php if ($state === 'ok'): ?>
  <h2 class="h3">You're on the list<?= $s['name'] ? ', ' . h(explode(' ', (string) $s['name'])[0]) : '' ?>!</h2>
  <p class="muted">Thank you for confirming. We'll send you new safaris, special offers and travel tips from across Kenya — never too often.</p>
<?php elseif ($state === 'already'): ?>
  <h2 class="h3">You're already subscribed</h2>
  <p class="muted">Nothing more to do — we'll be in touch with our next update.</p>
<?php elseif ($state === 'gone'): ?>
  <h2 class="h3">This link has expired</h2>
  <p class="muted">Sign-ups that aren't confirmed within <?= NL_PENDING_DAYS ?> days are removed. Please enter your email again at the bottom of any page.</p>
<?php else: ?>
  <h2 class="h3">That link didn't work</h2>
  <p class="muted">Please use the button in the email exactly as it was sent, or sign up again at the bottom of any page.</p>
<?php endif; ?>
  <p style="margin-top:28px"><a class="btn" href="<?= h(url('')) ?>">Back to the website</a></p>
</div></section>
<?php site_footer();
