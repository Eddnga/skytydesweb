<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$user = require_login();
$self = 'admin/subscribers.php' . (input('f') ? '?f=' . rawurlencode((string) input('f')) : '');

if (is_post()) {
    csrf_check();
    $do = (string) input('do');
    $ids = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))));
    if ($do === 'delete' && ($id = (int) input('id'))) $ids = [$id];

    if (in_array($do, ['delete', 'delete_selected', 'delete_bots', 'delete_pending'], true)) {
        require_delete($self);
        if ($do === 'delete_bots') {
            $ids = array_map(fn($s) => (int) $s['id'], array_filter(nl_screen("status = 'pending'"), fn($s) => $s['bot']));
        } elseif ($do === 'delete_pending') {
            $ids = array_map('intval', array_column(rows("SELECT id FROM subscribers WHERE status = 'pending'"), 'id'));
        }
        $ids = array_values($ids);
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $n = (int) val("SELECT COUNT(*) FROM subscribers WHERE id IN ($in)", $ids);
            $one = $n === 1 ? (string) val("SELECT email FROM subscribers WHERE id IN ($in)", $ids) : '';
            q("DELETE FROM subscribers WHERE id IN ($in)", $ids);
            $what = ['delete_bots' => 'likely bots', 'delete_pending' => 'unconfirmed sign-ups'][$do] ?? 'subscribers';
            audit('delete', 'subscribers', null, $one !== '' ? ['name' => $one, 'type' => 'subscriber'] : ['what' => "$n $what", 'type' => 'subscriber']);
            flash('ok', $n === 1 ? 'Subscriber removed.' : "$n $what removed.");
        } else {
            flash('ok', 'Nothing to remove.');
        }
    } elseif ($do === 'confirm' && is_admin($user) && $ids) {
        // for people you know personally (e.g. they asked you to add them)
        $in = implode(',', array_fill(0, count($ids), '?'));
        q("UPDATE subscribers SET status = 'confirmed', confirmed_at = ? WHERE status = 'pending' AND id IN ($in)", array_merge([now()], $ids));
        audit('update', 'subscribers', null, ['what' => count($ids) . ' marked as confirmed']);
        flash('ok', count($ids) === 1 ? 'Marked as confirmed — they will receive your newsletters.' : count($ids) . ' marked as confirmed.');
    } elseif ($do === 'ask' && is_admin($user)) {
        if (!mail_ready()) { flash('error', 'Set up the mail server first (Technical → Mail server).'); redirect($self); }
        // ask the selected (or every not-bot) unconfirmed person to confirm; 25 per click keeps your sender reputation safe
        $pool = array_filter(nl_screen("status = 'pending'"), fn($s) => !$s['bot'] && ($ids ? in_array((int) $s['id'], $ids, true) : true)
            && (empty($s['confirm_sent_at']) || strtotime((string) $s['confirm_sent_at']) < time() - 86400));
        $pool = array_slice(array_values($pool), 0, 25);
        foreach ($pool as $s) {
            q("UPDATE subscribers SET source = 'website', confirm_sent_at = ? WHERE id = ?", [now(), $s['id']]); // expires 14 days after this ask
            queue_confirm((string) $s['email'], $s['name'] ?: null);
        }
        audit('send', 'subscribers', null, ['what' => count($pool) . ' confirmation requests']);
        flash('ok', $pool ? count($pool) . ' confirmation email' . (count($pool) === 1 ? '' : 's') . ' on the way. Anyone who doesn\'t confirm within ' . NL_PENDING_DAYS . ' days is removed automatically.' : 'No one to ask — likely bots and anyone asked in the last day are skipped.');
    }
    redirect($self);
}

if (input('export') === 'csv') {
    if (!is_admin($user)) {
        audit('access_denied', 'page', null, ['page' => basename(__FILE__) . ' export', 'needs' => 'Admin']);
        http_response_code(403);
        exit('Only administrators can export personal data.');
    }
    audit('export', 'subscribers', null, ['what' => 'confirmed subscriber list (CSV)', 'rows' => (int) val("SELECT COUNT(*) FROM subscribers WHERE status = 'confirmed'")]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="skytydes-subscribers-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Email', 'Name', 'Joined', 'Confirmed']);
    foreach (rows("SELECT * FROM subscribers WHERE status = 'confirmed' ORDER BY created_at DESC") as $s) {
        fputcsv($out, array_map(fn($v) => preg_match('/^[=+\-@]/', (string) $v) ? "'" . $v : $v, [$s['email'], $s['name'], $s['created_at'], $s['confirmed_at']]));
    }
    exit;
}

$all = nl_screen();
$count = ['all' => count($all), 'confirmed' => 0, 'pending' => 0, 'bots' => 0];
foreach ($all as $s) {
    if ($s['status'] === 'confirmed') $count['confirmed']++;
    else { $count['pending']++; if ($s['bot']) $count['bots']++; }
}
$f = in_array(input('f'), ['confirmed', 'pending', 'bots'], true) ? (string) input('f') : ($count['bots'] ? 'bots' : 'all');
$list = array_values(array_filter($all, fn($s) => match ($f) {
    'confirmed' => $s['status'] === 'confirmed',
    'pending' => $s['status'] !== 'confirmed' && !$s['bot'],
    'bots' => $s['status'] !== 'confirmed' && $s['bot'],
    default => true,
}));
$shown = array_slice($list, 0, 500);
$blocked = (int) setting('nl_blocked', '0');
$canDel = can_delete();
admin_header('Newsletter subscribers', 'subscribers');
?>
<div class="stats">
  <div class="stat card"><?= icon('check', 22) ?><b><?= $count['confirmed'] ?></b><span>Confirmed — get your newsletters</span></div>
  <div class="stat card"><?= icon('mail', 22) ?><b><?= $count['pending'] - $count['bots'] ?></b><span>Waiting to confirm</span></div>
  <div class="stat card <?= $count['bots'] ? 'hl' : '' ?>"><?= icon('x', 22) ?><b><?= $count['bots'] ?></b><span>Likely bots</span></div>
  <div class="stat card"><?= icon('shield', 22) ?><b><?= $blocked ?></b><span>Bot sign-ups stopped at the door</span></div>
</div>

<?php if ($count['bots']): ?>
<div class="card bot-alert">
  <h3 style="margin-top:0">Bots have been signing up</h3>
  <p>These sign-ups use real people's email addresses (copied from the internet) with made-up names — for example an address like <em>jennifer.farman@…</em> with the name “Woodrow”. Those people never asked to hear from you. Emailing them gets your emails marked as spam, so it's best to remove them.</p>
  <p class="muted small" style="margin-bottom:0">New sign-ups now have to confirm by email before they join, so this won't build up again.</p>
  <?php if ($canDel): ?>
  <form method="post" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="do" value="delete_bots"><button class="btn danger" data-confirm="Remove all <?= $count['bots'] ?> likely bots? This can't be undone."><?= icon('trash', 18) ?> Remove all <?= $count['bots'] ?> likely bots</button></form>
  <?php else: ?><p class="small" style="margin-bottom:0"><strong>Ask the super admin to remove them.</strong></p><?php endif; ?>
</div>
<?php endif; ?>

<div class="toolbar">
  <nav class="tabs">
    <?php foreach (['all' => 'All', 'confirmed' => 'Confirmed', 'pending' => 'Waiting', 'bots' => 'Likely bots'] as $k => $lbl): $n = $k === 'pending' ? $count['pending'] - $count['bots'] : $count[$k]; ?>
      <a href="<?= url('admin/subscribers.php?f=' . $k) ?>" class="<?= $f === $k ? 'on' : '' ?>"><?= $lbl ?><b><?= $n ?></b></a>
    <?php endforeach; ?>
  </nav>
  <div class="actions">
    <?php if (is_admin($user)): ?><a class="btn sm" href="<?= url('admin/newsletter.php') ?>"><?= icon('send', 16) ?> Newsletters</a><a class="btn ghost sm" href="<?= url('admin/subscribers.php?export=csv') ?>">Export confirmed (CSV)</a><?php endif; ?>
  </div>
</div>

<?php if ($shown): ?>
<form method="post" id="bulk" class="bulkbar"><?= csrf_field() ?>
  <span class="muted small"><b data-count-for="ids[]">0</b> selected</span>
  <?php if (is_admin($user) && $f !== 'confirmed'): ?>
    <button class="btn ghost sm" name="do" value="ask" data-needs="ids[]" title="Sends a 'please confirm' email. Likely bots are skipped.">Ask to confirm</button>
    <button class="btn ghost sm" name="do" value="confirm" data-needs="ids[]" data-confirm="Only mark people as confirmed if they personally asked to join. Continue?">Mark confirmed</button>
  <?php endif; ?>
  <?php if ($canDel): ?><button class="btn ghost sm danger" name="do" value="delete_selected" data-needs="ids[]" data-confirm="Remove the selected subscribers?">Remove selected</button><?php endif; ?>
</form>
<?php endif; ?>

<div class="card table-wrap">
<?php if (!$shown): ?><p class="empty"><?= $count['all'] ? 'Nobody here.' : 'No subscribers yet. The sign-up box is in the website footer.' ?></p><?php else: ?>
<table class="table"><thead><tr><th style="width:34px"><input type="checkbox" data-check-all="ids[]" aria-label="Select all"></th><th>Email</th><th>Name</th><th>Status</th><th>Joined</th><th></th></tr></thead><tbody>
<?php foreach ($shown as $s): ?>
  <tr>
    <td><input type="checkbox" name="ids[]" value="<?= (int) $s['id'] ?>" form="bulk" aria-label="Select <?= h($s['email']) ?>"></td>
    <td data-l="Email"><?= h($s['email']) ?></td>
    <td data-l="Name"><?= h($s['name']) ?></td>
    <td data-l="Status">
      <?php if ($s['status'] === 'confirmed'): ?><span class="pill ok">Confirmed</span>
      <?php elseif ($s['bot']): ?><span class="pill warn" title="<?= h(implode(' · ', $s['why'])) ?>">Likely bot</span><div class="muted small"><?= h(implode(' · ', $s['why'])) ?></div>
      <?php else: ?><span class="pill gold">Waiting</span><?php if ($s['why']): ?><div class="muted small"><?= h(implode(' · ', $s['why'])) ?></div><?php endif; ?>
      <?php endif; ?>
    </td>
    <td data-l="Joined" class="muted small"><?= h(fdate($s['created_at'], 'j M Y, H:i')) ?></td>
    <td class="right"><?php if ($canDel): ?><form method="post" class="inline" data-confirm="Remove this subscriber?"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><button class="ib danger" title="Remove"><?= icon('trash', 18) ?></button></form><?php endif; ?></td>
  </tr>
<?php endforeach; ?>
</tbody></table>
<?php if (count($list) > 500): ?><p class="muted small" style="padding:10px 14px">Showing the newest 500 of <?= count($list) ?>.</p><?php endif; ?>
<?php endif; ?>
</div>
<?php if ($canDel && $count['pending']): ?>
<form method="post" style="margin-top:14px"><?= csrf_field() ?><input type="hidden" name="do" value="delete_pending"><button class="btn ghost sm danger" data-confirm="Remove everyone who hasn't confirmed (<?= $count['pending'] ?>)? Confirmed subscribers stay.">Remove everyone who hasn't confirmed (<?= $count['pending'] ?>)</button></form>
<?php endif; ?>
<p class="muted small">How it works: when someone joins on the website we email them a button to confirm. Only confirmed people get your newsletters. Sign-ups that aren't confirmed within <?= NL_PENDING_DAYS ?> days are removed automatically.</p>
<?php admin_footer();
