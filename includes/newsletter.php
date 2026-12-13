<?php
/**
 * Newsletter: double opt-in subscribers, bot screening and batch sending.
 *
 * Joining: the footer form → a "please confirm" email → the subscriber taps the link → confirmed,
 * then the welcome email. Only confirmed subscribers ever receive newsletters.
 * Bots: the form carries a signed timestamp and a value set by JavaScript on real interaction;
 * instant, script-less or over-limit sign-ups are dropped silently (the bot is told "success").
 */
declare(strict_types=1);

const NL_PENDING_DAYS = 14;        // unconfirmed sign-ups are removed after this
const NL_MIN_SECONDS = 3;          // a person needs at least this long to fill the box
const NL_PENDING_HOURLY_CAP = 40;  // new sign-ups accepted per hour, site-wide

/* ---------- form protection ---------- */

/** Hidden fields for the sign-up form: a signed "page loaded at" time. */
function nl_form_stamp(): string
{
    $t = (string) time();
    $sig = substr(hash_hmac('sha256', 'nl-form|' . $t, secret_key()), 0, 16);
    return '<input type="hidden" name="ts" value="' . $t . '.' . $sig . '"><input type="hidden" name="js" value="" data-human>';
}

/** Seconds since the form was shown, or null if the stamp is missing / forged / older than a day. */
function nl_form_age(string $stamp): ?int
{
    if (!preg_match('/^(\d{9,11})\.([a-f0-9]{16})$/', $stamp, $m)) return null;
    if (!hash_equals(substr(hash_hmac('sha256', 'nl-form|' . $m[1], secret_key()), 0, 16), $m[2])) return null;
    $age = time() - (int) $m[1];
    return ($age < 0 || $age > 86400) ? null : $age;
}

/** Counts a blocked bot sign-up (for the Subscribers page) without filling the activity log. */
function nl_count_blocked(string $why): void
{
    set_setting('nl_blocked', (string) ((int) setting('nl_blocked', '0') + 1));
    set_setting('nl_blocked_last', now() . ' · ' . $why);
}

/* ---------- confirmation ---------- */

function nl_token(string $email, string $purpose = 'confirm'): string
{
    return substr(hash_hmac('sha256', $purpose . '|' . strtolower($email), secret_key()), 0, 32);
}
function nl_confirm_url(string $email): string
{
    return abs_url('confirm.php?e=' . rawurlencode(strtolower($email)) . '&t=' . nl_token($email));
}

/** Sends the "please confirm" email after the page has answered. */
function queue_confirm(string $email, ?string $name = null): void
{
    if (!mail_ready()) return;
    after_response(function () use ($email, $name) {
        if (!mail_allowed($email, 'confirm')) return;
        [$s, $h, $t] = render_email('confirm', $email, $name, ['button_url' => nl_confirm_url($email), 'button_label' => 'Yes, sign me up']);
        $err = send_mail($email, $s, $h, $t, 'confirm', null, false);
        if (!$err) q('UPDATE subscribers SET confirm_sent_at = ? WHERE email = ?', [now(), $email]);
    });
}

/* ---------- bot screening of the list ---------- */

const NL_DISPOSABLE = ['mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'temp-mail.org', 'yopmail.com', 'trashmail.com', 'sharklasers.com', 'getnada.com', 'dispostable.com', 'maildrop.cc', 'fakeinbox.com'];

/** Strips accents and non-letters: "José-Luis" → "joseluis". */
function nl_letters(string $s): string
{
    $s = strtolower($s);
    if (function_exists('iconv')) $s = (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    return preg_replace('/[^a-z]/', '', $s);
}

/**
 * Why a subscriber looks like a bot. Returns [score, reasons]. Score 3+ = likely bot.
 * $burst: sign-ups within 10 minutes of this one; $sameIp: sign-ups from the same address.
 */
function nl_flags(array $s, int $burst, int $sameIp, int $day = 0): array
{
    $score = 0; $why = [];
    $email = strtolower((string) $s['email']);
    [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
    $name = nl_letters((string) ($s['name'] ?? ''));
    $loc = nl_letters($local);
    if ($name !== '' && strlen($name) >= 3 && $loc !== '') {
        $first = substr($name, 0, 3);
        // a real person's name usually appears in their address ("jennifer.farman" ↔ "Jennifer")
        if (!str_contains($loc, $name) && !str_contains($loc, $first) && !str_contains($name, substr($loc, 0, 4))) {
            $score += 2; $why[] = 'name doesn’t match the email';
        }
    }
    if ($burst >= 5) { $score += 2; $why[] = $burst . ' sign-ups within 10 minutes'; }
    elseif ($day >= 8) { $score += 1; $why[] = $day . ' sign-ups within 6 hours'; }
    if ($sameIp >= 3) { $score += 1; $why[] = $sameIp . ' sign-ups from the same internet address'; }
    if (in_array($domain, NL_DISPOSABLE, true)) { $score += 3; $why[] = 'throwaway email service'; }
    if ($s['secs'] !== null && (int) $s['secs'] < NL_MIN_SECONDS) { $score += 3; $why[] = 'form filled instantly'; }
    if (preg_match('/[a-z]{3,}\d{4,}@/', $email) && $name === '') { $score += 1; $why[] = 'random-looking address'; }
    return [$score, $why];
}

/** All subscribers with their bot score, newest first. */
function nl_screen(string $where = '1=1', array $params = []): array
{
    $list = rows("SELECT * FROM subscribers WHERE $where ORDER BY created_at DESC", $params);
    if (!$list) return [];
    $times = array_map(fn($r) => strtotime((string) $r['created_at']), rows('SELECT created_at FROM subscribers'));
    sort($times);
    $ips = [];
    foreach (rows('SELECT ip, COUNT(*) n FROM subscribers WHERE ip IS NOT NULL GROUP BY ip') as $r) $ips[(string) $r['ip']] = (int) $r['n'];
    foreach ($list as &$s) {
        $t = strtotime((string) $s['created_at']);
        $burst = $day = 0;
        foreach ($times as $x) { $d = abs($x - $t); if ($d <= 600) $burst++; if ($d <= 21600) $day++; }
        [$s['score'], $s['why']] = nl_flags($s, $burst - 1, $ips[(string) $s['ip']] ?? 0, $day - 1);
        $s['bot'] = $s['score'] >= 3;
    }
    return $list;
}

/* ---------- newsletters ---------- */

/** Builds one newsletter email for a subscriber. */
function nl_render(array $c, string $email, ?string $name = null): array
{
    $img = $c['image'] ? abs_url('uploads/' . preg_replace('/\.(jpg|png)$/', '_sm.$1', ltrim((string) $c['image'], '/'))) : ''; // 760px copy
    $extra = ['image_url' => $img];
    if (!empty($c['button_url']) && preg_match('#^https?://#', (string) $c['button_url'])) {
        $sep = str_contains((string) $c['button_url'], '?') ? '&' : '?';
        $u = (string) $c['button_url'];
        if (str_starts_with($u, abs_url(''))) $u .= $sep . 'utm_source=newsletter&utm_medium=email&utm_campaign=nl' . (int) ($c['id'] ?? 0);
        $extra['button_url'] = $u;
        $extra['button_label'] = $c['button_label'] ?: 'Find out more';
    }
    return render_email('newsletter', $email, $name, $extra, [
        'subject' => (string) $c['subject'],
        'preheader' => (string) ($c['preheader'] ?? ''),
        'heading' => (string) ($c['heading'] ?: $c['subject']),
        'body' => (string) ($c['body'] ?? ''),
        'contacts' => tpl('welcome', 'contacts'),
        'wa_text' => 'Hi SkyTydes! I saw your newsletter: ' . $c['subject'],
        'cta_label' => '',
        'signoff' => "Warm regards,\nThe SkyTydes Safaris team",
    ]);
}

/** Queues a newsletter for every confirmed subscriber and starts sending. Returns the recipient count. */
function nl_start(int $id): int
{
    $c = row('SELECT * FROM campaigns WHERE id = ?', [$id]);
    if (!$c || $c['status'] !== 'draft') return 0;
    $subs = rows("SELECT email, name FROM subscribers WHERE status = 'confirmed' ORDER BY id");
    foreach ($subs as $s) {
        try { insert('campaign_sends', ['campaign_id' => $id, 'email' => $s['email'], 'name' => $s['name'], 'status' => 'queued']); } catch (Throwable $e) { /* duplicate */ }
    }
    $n = (int) val("SELECT COUNT(*) FROM campaign_sends WHERE campaign_id = ?", [$id]);
    q("UPDATE campaigns SET status = 'sending', total = ?, started_at = ?, updated_at = ? WHERE id = ?", [$n, now(), now(), $id]);
    set_setting('nl_active', (string) $id);
    return $n;
}

function nl_batch_size(): int { return max(5, min(60, (int) (setting('nl_batch') ?: 20))); }
/** Roughly how long sending to $n people takes, in words. */
function nl_eta(int $n): string
{
    if ($n <= 0) return 'no time';
    $b = nl_batch_size(); $cap = nl_hourly_cap();
    $mins = (int) (intdiv($n - 1, $cap) * 60 + ceil((($n - 1) % $cap + 1) / $b));
    $h = round($mins / 60, 1);
    return $mins < 60 ? $mins . ' minute' . ($mins === 1 ? '' : 's') : ($h <= 1.1 ? 'an hour' : 'about ' . $h . ' hours');
}
function nl_hourly_cap(): int { return max(20, min(1000, (int) (setting('nl_hourly') ?: 150))); }

/**
 * Sends the next small batch of the newsletter being sent, at most once a minute and within
 * the hourly limit — so the mailbox provider never sees a sudden flood. Called after ordinary
 * page views, from the newsletter page while it is open, and from cron.php.
 */
function nl_tick(bool $force = false): ?array
{
    $id = (int) setting('nl_active', '0');
    if (!$id || !mail_ready()) return null;
    if (!$force && time() - (int) setting('nl_last_tick', '0') < 55) return null;
    $lockf = STORAGE . '/nl.lock';
    $lock = @fopen($lockf, 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return null;
    try {
        set_setting('nl_last_tick', (string) time());
        $c = row('SELECT * FROM campaigns WHERE id = ?', [$id]);
        if (!$c || $c['status'] !== 'sending') { set_setting('nl_active', '0'); return null; }
        $hour = (int) val("SELECT COUNT(*) FROM email_log WHERE template = 'newsletter' AND status = 'sent' AND created_at >= ?", [date('Y-m-d H:i:s', time() - 3600)]);
        $room = min(nl_batch_size(), nl_hourly_cap() - $hour);
        $sent = $failed = 0;
        if ($room > 0) {
            @set_time_limit(120);
            foreach (rows("SELECT * FROM campaign_sends WHERE campaign_id = ? AND status = 'queued' ORDER BY id LIMIT $room", [$id]) as $r) {
                // unsubscribed (or removed) since the send started: skip
                if (!val("SELECT COUNT(*) FROM subscribers WHERE email = ? AND status = 'confirmed'", [$r['email']])) {
                    q("UPDATE campaign_sends SET status = 'skipped', error = 'unsubscribed' WHERE id = ?", [$r['id']]);
                    continue;
                }
                [$s, $h, $t] = nl_render($c, (string) $r['email'], $r['name']);
                $err = send_mail((string) $r['email'], $s, $h, $t, 'newsletter', null, true);
                q('UPDATE campaign_sends SET status = ?, error = ?, sent_at = ? WHERE id = ?', [$err ? 'failed' : 'sent', $err ? mb_substr($err, 0, 250) : null, now(), $r['id']]);
                $err ? $failed++ : $sent++;
            }
        }
        $left = (int) val("SELECT COUNT(*) FROM campaign_sends WHERE campaign_id = ? AND status = 'queued'", [$id]);
        $done = (int) val("SELECT COUNT(*) FROM campaign_sends WHERE campaign_id = ? AND status = 'sent'", [$id]);
        $bad = (int) val("SELECT COUNT(*) FROM campaign_sends WHERE campaign_id = ? AND status = 'failed'", [$id]);
        q('UPDATE campaigns SET sent = ?, failed = ?, updated_at = ? WHERE id = ?', [$done, $bad, now(), $id]);
        if ($left === 0) {
            q("UPDATE campaigns SET status = 'sent', finished_at = ? WHERE id = ?", [now(), $id]);
            set_setting('nl_active', '0');
            $GLOBALS['AUDIT_AS_SYSTEM'] = true;
            audit('newsletter_sent', 'campaigns', $id, ['name' => $c['subject'], 'what' => "$done sent" . ($bad ? ", $bad failed" : '')]);
            $GLOBALS['AUDIT_AS_SYSTEM'] = false;
        }
        return ['sent' => $sent, 'failed' => $failed, 'left' => $left];
    } finally {
        flock($lock, LOCK_UN); fclose($lock);
    }
}

/** On ordinary page views: send the next newsletter batch (after the page is delivered) and tidy up daily. */
function nl_maybe_background(): void
{
    if (PHP_SAPI === 'cli' || !is_file(ROOT . '/config.php')) return;
    try {
        if ((int) setting('nl_active', '0') && time() - (int) setting('nl_last_tick', '0') >= 55) {
            after_response(function () { nl_tick(); });
        }
        if (time() - (int) setting('nl_cleanup_last', '0') > 86400) {
            set_setting('nl_cleanup_last', (string) time());
            // unconfirmed sign-ups expire; they never asked twice
            $cut = date('Y-m-d H:i:s', time() - NL_PENDING_DAYS * 86400);
            $n = (int) val("SELECT COUNT(*) FROM subscribers WHERE status = 'pending' AND (source IS NULL OR source <> 'legacy') AND COALESCE(confirm_sent_at, created_at) < ?", [$cut]);
            if ($n) {
                q("DELETE FROM subscribers WHERE status = 'pending' AND (source IS NULL OR source <> 'legacy') AND COALESCE(confirm_sent_at, created_at) < ?", [$cut]);
                $GLOBALS['AUDIT_AS_SYSTEM'] = true;
                audit('delete', 'subscribers', null, ['what' => "$n unconfirmed sign-ups older than " . NL_PENDING_DAYS . ' days', 'type' => 'subscriber']);
                $GLOBALS['AUDIT_AS_SYSTEM'] = false;
            }
        }
    } catch (Throwable $e) {
        error_log('newsletter background: ' . $e->getMessage());
    }
}
