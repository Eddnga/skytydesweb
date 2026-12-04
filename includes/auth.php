<?php
declare(strict_types=1);

const SESSION_IDLE_MINUTES = 30;
const LOGIN_MAX_FAILS = 5;
const LOGIN_LOCK_MINUTES = 15;

function current_user(): ?array
{
    static $u = false;
    if ($u !== false) return $u;
    $u = null;
    if (!empty($_SESSION['uid'])) {
        if (time() - ($_SESSION['last_seen'] ?? 0) > SESSION_IDLE_MINUTES * 60) {
            audit('session_expired', 'user', (int) $_SESSION['uid'], ['after_minutes' => SESSION_IDLE_MINUTES]);
            logout();
            return null;
        }
        // bind the session to the browser that created it
        if (($_SESSION['ua'] ?? '') !== hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '')) {
            audit('session_blocked', 'user', (int) $_SESSION['uid'], ['reason' => 'session used from a different browser']);
            logout();
            return null;
        }
        $_SESSION['last_seen'] = time();
        $u = row('SELECT id, name, email, role, must_change_pw, pw_changed_at FROM users WHERE id = ? AND active = 1', [(int) $_SESSION['uid']]);
        // a password reset (by anyone) signs the account out on every other device
        if ($u && (string) ($u['pw_changed_at'] ?? '') !== (string) ($_SESSION['pwv'] ?? '')) {
            audit('session_ended', 'user', (int) $u['id'], ['reason' => 'password was changed']);
            $u = null;
        }
        if (!$u) logout();
    }
    return $u;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        $_SESSION['after_login'] = $_SERVER['REQUEST_URI'] ?? '';
        redirect('admin/login.php');
    }
    // a temporary password set by the super admin must be changed before anything else
    if (!empty($u['must_change_pw']) && !in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['account.php', 'logout.php'], true)) {
        flash('error', 'Please choose your own password to continue.');
        redirect('admin/account.php');
    }
    return $u;
}

/** Roles, highest first: superadmin (owner, sees everything) → admin → editor. */
function role_rank(?string $role): int
{
    return ['superadmin' => 3, 'admin' => 2, 'editor' => 1][$role ?? ''] ?? 0;
}
function is_admin(?array $u = null): bool
{
    $u = $u ?? current_user();
    return $u && role_rank($u['role']) >= 2;
}
function is_super(?array $u = null): bool
{
    $u = $u ?? current_user();
    return $u && $u['role'] === 'superadmin';
}
/** Deleting anything is for the super admin only. Admins and editors can add and edit. */
function can_delete(?array $u = null): bool
{
    return is_super($u);
}
/** Stops a delete by anyone who is not the super admin, logs it and returns to $back. */
function require_delete(string $back): void
{
    if (can_delete()) return;
    audit('access_denied', 'delete', null, ['page' => strtok($_SERVER['REQUEST_URI'] ?? '', '?'), 'needs' => 'Super admin']);
    flash('error', 'Only the super admin can delete. You can hide or edit it instead.');
    redirect($back);
}
function role_label(string $role): string
{
    return ['superadmin' => 'Super admin', 'admin' => 'Admin', 'editor' => 'Editor'][$role] ?? ucfirst($role);
}
function require_role(string $role): array
{
    $u = require_login();
    if (role_rank($u['role']) < role_rank($role)) {
        audit('access_denied', 'page', null, ['page' => strtok($_SERVER['REQUEST_URI'] ?? '', '?'), 'needs' => role_label($role)]);
        http_response_code(403);
        exit($role === 'superadmin' ? 'Only the super admin can open this page.' : 'Only administrators can open this page.');
    }
    return $u;
}

function login_locked(string $email): bool
{
    $since = date('Y-m-d H:i:s', time() - LOGIN_LOCK_MINUTES * 60);
    $byIp = (int) val('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND success = 0 AND attempted_at >= ?', [client_ip(), $since]);
    $byEmail = (int) val('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND success = 0 AND attempted_at >= ?', [strtolower($email), $since]);
    return $byIp >= LOGIN_MAX_FAILS * 2 || $byEmail >= LOGIN_MAX_FAILS;
}

function attempt_login(string $email, string $password): bool|string
{
    $email = strtolower(trim($email));
    if (login_locked($email)) return 'locked';
    $u = row('SELECT * FROM users WHERE email = ? AND active = 1', [$email]);
    // always run a hash check so response time does not reveal valid emails
    $hash = $u['password_hash'] ?? '$2y$10$GiRYQ1f9YfYiB2ODaIrebOhHohaPUMzhnJkO6x2.Bbz44XIeIUqfC';
    $ok = password_verify($password, $hash) && $u;
    insert('login_attempts', ['email' => $email, 'ip' => client_ip(), 'success' => $ok ? 1 : 0, 'attempted_at' => now()]);
    if (!$ok) {
        audit('login_failed', 'user', $u ? (int) $u['id'] : null, ['email' => $email, 'reason' => $u ? 'wrong password' : 'unknown email']);
        if (login_locked($email)) audit('login_locked', 'user', $u ? (int) $u['id'] : null, ['email' => $email, 'minutes' => LOGIN_LOCK_MINUTES]);
        return false;
    }

    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $u['id'];
    $_SESSION['last_seen'] = time();
    $_SESSION['ua'] = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    $_SESSION['pwv'] = (string) ($u['pw_changed_at'] ?? '');
    unset($_SESSION['csrf']);
    q('UPDATE users SET last_login_at = ? WHERE id = ?', [now(), $u['id']]);
    audit('login', 'user', (int) $u['id'], ['browser' => ua_summary()]);
    return true;
}

function logout(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

function password_problems(string $p): ?string
{
    if (strlen($p) < 10) return 'Use at least 10 characters.';
    if (!preg_match('/[A-Za-z]/', $p) || !preg_match('/\d/', $p)) return 'Mix letters and numbers.';
    return null;
}

/* ---------- invites & password reset links (one-time, expiring) ---------- */

const TOKEN_HOURS = ['invite' => 72, 'reset' => 24];

/** Marks a password change: signs the user out elsewhere and keeps this browser signed in if it is theirs. */
function password_changed(int $uid, string $hash, bool $mustChange = false): void
{
    $at = now();
    q('UPDATE users SET password_hash = ?, pw_changed_at = ?, must_change_pw = ?, token_hash = NULL, token_kind = NULL, token_expires = NULL WHERE id = ?',
        [$hash, $at, $mustChange ? 1 : 0, $uid]);
    if ((int) ($_SESSION['uid'] ?? 0) === $uid) $_SESSION['pwv'] = $at;
}

/** Creates a fresh invite or reset token for a user (older ones stop working) and returns the link. */
function user_link(int $uid, string $kind): string
{
    $secret = bin2hex(random_bytes(24));
    q('UPDATE users SET token_hash = ?, token_kind = ?, token_expires = ? WHERE id = ?',
        [hash('sha256', $secret), $kind, date('Y-m-d H:i:s', time() + TOKEN_HOURS[$kind] * 3600), $uid]);
    return abs_url('admin/set-password.php?t=' . $uid . '.' . $secret);
}

/** Returns the user a link belongs to, or null if it is wrong, used or expired. */
function user_from_link(string $t): ?array
{
    if (!preg_match('/^(\d{1,9})\.([a-f0-9]{48})$/', $t, $m)) return null;
    $u = row('SELECT * FROM users WHERE id = ?', [(int) $m[1]]);
    if (!$u || !$u['token_hash'] || !hash_equals((string) $u['token_hash'], hash('sha256', $m[2]))) return null;
    if (strtotime((string) $u['token_expires']) < time()) return null;
    return $u;
}

/** Emails an invite or reset link. Returns an error message or null. */
function email_user_link(array $u, string $kind, string $byName): ?string
{
    if (!mail_ready()) return 'Set up the mail server first (Dashboard → Emails), or set a temporary password instead.';
    $link = user_link((int) $u['id'], $kind);
    $site = setting('site_name', 'SkyTydes Safaris');
    $first = explode(' ', trim((string) $u['name']))[0] ?: 'there';
    $hrs = TOKEN_HOURS[$kind];
    if ($kind === 'invite') {
        $subject = "You're invited to the $site dashboard";
        $lead = "<p>Hi " . h($first) . ",</p><p>" . h($byName) . " has invited you to the <strong>" . h($site) . "</strong> website dashboard as <strong>" . h(role_label((string) $u['role'])) . "</strong>.</p><p>Tap the button to choose your password. The link works once and expires in $hrs hours.</p>";
        $btn = 'Set up my account';
    } else {
        $subject = "Reset your $site dashboard password";
        $lead = "<p>Hi " . h($first) . ",</p><p>A password reset was requested for your <strong>" . h($site) . "</strong> dashboard account (" . h((string) $u['email']) . ").</p><p>Tap the button to choose a new password. The link works once and expires in $hrs hours. If you didn't expect this, you can ignore this email — your password stays the same.</p>";
        $btn = 'Choose a new password';
    }
    $html = system_email_html($subject, $lead, $link, $btn);
    $text = strip_tags(str_replace(['</p>', '<br>'], "\n\n", $lead)) . "\n$btn: $link\n";
    $err = send_mail((string) $u['email'], $subject, $html, $text, 'account_' . $kind, null, false);
    if (!$err && $kind === 'invite') q('UPDATE users SET invited_at = ? WHERE id = ?', [now(), $u['id']]);
    return $err;
}

/** Plain branded email for account messages (invites, resets, backups). */
function system_email_html(string $title, string $bodyHtml, ?string $url = null, string $btn = ''): string
{
    $logo = abs_url('assets/img/email-logo-color.png'); // colour logo: these emails have a white card
    $green = '#01400f'; $gold = '#eca403';
    $button = $url ? '<p style="margin:28px 0"><a href="' . h($url) . '" style="background:' . $green . ';color:#fff;text-decoration:none;padding:13px 24px;border-radius:10px;font-weight:600;display:inline-block">' . h($btn) . '</a></p><p style="font-size:12px;color:#6b776d;word-break:break-all">Or copy this link: ' . h($url) . '</p>' : '';
    return '<!doctype html><html><body style="margin:0;background:#f3f2ee;font-family:Arial,Helvetica,sans-serif;color:#1d2a1f">'
        . '<div style="max-width:560px;margin:0 auto;padding:28px 16px"><div style="background:#fff;border-radius:16px;padding:32px 28px;border-top:4px solid ' . $gold . '">'
        . '<img src="' . h($logo) . '" alt="' . h(setting('site_name', 'SkyTydes Safaris')) . '" width="150" style="display:block;margin-bottom:22px">'
        . '<h1 style="font-size:21px;color:' . $green . ';margin:0 0 16px">' . h($title) . '</h1><div style="font-size:15px;line-height:1.6">' . $bodyHtml . '</div>' . $button
        . '</div><p style="font-size:12px;color:#6b776d;text-align:center;margin-top:16px">' . h(setting('site_name', 'SkyTydes Safaris')) . ' · ' . h(abs_url('')) . '</p></div></body></html>';
}
