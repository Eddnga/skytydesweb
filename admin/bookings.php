<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('admin');

if (is_post()) {
    csrf_check();
    // ----- new booking (optionally with a new client) -----
    $clientId = (int) input('client_id');
    if (!$clientId && input('c_name') !== '') {
        $clientId = insert('clients', ['name' => mb_substr(input('c_name'), 0, 160), 'phone' => mb_substr(input('c_phone'), 0, 40) ?: null,
            'email' => filter_var(input('c_email'), FILTER_VALIDATE_EMAIL) ? input('c_email') : null, 'country' => mb_substr(input('c_country'), 0, 80) ?: null,
            'residency' => isset(RESIDENCY[input('residency')]) ? input('residency') : 'non_resident', 'created_at' => now(), 'updated_at' => now()]);
        audit('create', 'clients', $clientId, ['name' => input('c_name'), 'type' => 'client']);
    }
    $client = $clientId ? row('SELECT * FROM clients WHERE id = ?', [$clientId]) : null;
    if (!$client) { flash('error', 'Choose a client or enter a new client\'s name.'); redirect('admin/bookings.php?add=1'); }
    $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('start_date')) ? input('start_date') : null;
    $end = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('end_date')) ? input('end_date') : null;
    if ($start && $end && $end < $start) [$start, $end] = [$end, $start];
    $ref = next_number('booking');
    $bid = insert('bookings', [
        'ref' => $ref, 'client_id' => $clientId, 'lead_id' => (int) input('lead_id') ?: null,
        'title' => mb_substr(input('title'), 0, 200) ?: 'Safari for ' . $client['name'], 'start_date' => $start, 'end_date' => $end,
        'adults' => max(1, min(99, (int) input('adults', '2'))), 'children' => max(0, min(99, (int) input('children', '0'))),
        'residency' => isset(RESIDENCY[input('residency')]) ? input('residency') : $client['residency'], 'guests' => mb_substr(input('guests'), 0, 2000) ?: $client['name'],
        'status' => 'enquiry', 'notes' => mb_substr(input('notes'), 0, 4000) ?: null, 'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now(),
    ]);
    if ((int) input('lead_id')) {
        try { q("UPDATE leads SET booking_id = ?, status = 'contacted' WHERE id = ?", [$bid, (int) input('lead_id')]); } catch (Throwable $e) {}
    }
    audit('create', 'bookings', $bid, ['name' => $ref . ' — ' . $client['name'], 'type' => 'booking']);
    flash('ok', "Booking $ref created. Next: make a quotation.");
    redirect('admin/booking.php?id=' . $bid);
}

$f = array_key_exists(input('f'), BOOKING_STATUS) ? input('f') : '';
$qs = mb_substr(input('q'), 0, 60);
$where = []; $args = [];
if ($f) { $where[] = 'b.status = ?'; $args[] = $f; }
if ($qs !== '') { $where[] = '(b.ref LIKE ? OR b.title LIKE ? OR c.name LIKE ? OR c.phone LIKE ?)'; array_push($args, "%$qs%", "%$qs%", "%$qs%", "%$qs%"); }
$W = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$list = rows("SELECT b.*, c.name client, c.phone,
    (SELECT total FROM billing_docs d WHERE d.booking_id = b.id AND d.type = 'invoice' AND d.status <> 'cancelled' ORDER BY d.id DESC LIMIT 1) inv_total,
    (SELECT id FROM billing_docs d WHERE d.booking_id = b.id AND d.type = 'invoice' AND d.status <> 'cancelled' ORDER BY d.id DESC LIMIT 1) inv_id,
    (SELECT currency FROM billing_docs d WHERE d.booking_id = b.id ORDER BY d.id DESC LIMIT 1) cur,
    (SELECT total FROM billing_docs d WHERE d.booking_id = b.id AND d.type = 'quote' ORDER BY d.id DESC LIMIT 1) q_total
    FROM bookings b LEFT JOIN clients c ON c.id = b.client_id $W ORDER BY COALESCE(b.start_date, '9999-12-31') ASC, b.id DESC LIMIT 300", $args);
$counts = array_column(rows('SELECT status, COUNT(*) n FROM bookings GROUP BY status'), 'n', 'status');
$clients = rows('SELECT id, name, phone, residency FROM clients ORDER BY name');
$lead = (int) input('lead') ? row('SELECT * FROM leads WHERE id = ?', [(int) input('lead')]) : null;
$hasPrices = (int) val('SELECT COUNT(*) FROM hotels') + (int) val('SELECT COUNT(*) FROM transport');

admin_header('Bookings', 'bookings');
?>
<?php if (!$hasPrices): ?><div class="notice">Tip: add your <a href="<?= url('admin/hotels.php') ?>">hotels</a>, <a href="<?= url('admin/content.php?type=transport') ?>">transport</a> and <a href="<?= url('admin/content.php?type=extras') ?>">park fees</a> first — quotes then price themselves. Check <a href="<?= url('admin/billing.php') ?>">Billing settings</a> too.</div><?php endif; ?>
<div class="toolbar">
  <nav class="seg"><a href="<?= url('admin/bookings.php') ?>" class="<?= $f === '' ? 'on' : '' ?>">All</a><?php foreach (BOOKING_STATUS as $k => $l): ?><a href="<?= url('admin/bookings.php?f=' . $k) ?>" class="<?= $f === $k ? 'on' : '' ?>"><?= h($l) ?><?= !empty($counts[$k]) ? ' · ' . (int) $counts[$k] : '' ?></a><?php endforeach; ?></nav>
  <div style="display:flex;gap:8px;flex-wrap:wrap"><form method="get" class="inline"><input type="hidden" name="f" value="<?= h($f) ?>"><input name="q" value="<?= h($qs) ?>" placeholder="Search ref, client, phone…" class="sel-sm"></form>
  <button type="button" class="btn" data-modal-open="addModal"><?= icon('plus', 18) ?> New booking</button></div>
</div>
<?php if (!$list): ?><div class="card empty-state"><p><b>No bookings<?= $f || $qs ? ' match' : ' yet' ?>.</b><br><span class="muted">Start one with “New booking”, or from a WhatsApp lead.</span></p></div><?php else: ?>
<div class="card table-wrap"><table class="table">
  <thead><tr><th>Booking</th><th>Client</th><th>Travel</th><th>Guests</th><th>Status</th><th class="right">Value</th></tr></thead><tbody>
  <?php foreach ($list as $b): $val = $b['inv_total'] ?? $b['q_total']; $bal = $b['inv_id'] ? (float) $b['inv_total'] - paid_total((int) $b['inv_id']) : null; ?>
    <tr class="rowlink" data-href="<?= url('admin/booking.php?id=' . (int) $b['id']) ?>">
      <td data-l="Booking"><div class="cv"><a class="nowrap" href="<?= url('admin/booking.php?id=' . (int) $b['id']) ?>"><strong><?= h($b['ref']) ?></strong></a><br><span class="small muted"><?= h(excerpt($b['title'], 50)) ?></span></div></td>
      <td data-l="Client"><div class="cv"><?= h((string) $b['client']) ?><br><span class="small muted nowrap"><?= h((string) $b['phone']) ?></span></div></td>
      <td data-l="Travel" class="nowrap"><?= $b['start_date'] ? h(fdate($b['start_date'], 'j M') . ' – ' . fdate($b['end_date'] ?: $b['start_date'], 'j M Y')) : '<span class="muted">Dates TBC</span>' ?></td>
      <td data-l="Guests"><?= (int) $b['adults'] ?> + <?= (int) $b['children'] ?></td>
      <td data-l="Status"><span class="pill st-<?= h($b['status']) ?>"><?= h(BOOKING_STATUS[$b['status']] ?? $b['status']) ?></span></td>
      <td data-l="Value" class="right nowrap"><div class="cv"><?= $val !== null ? h(cur($val, $b['cur'] ?: 'USD')) : '—' ?><?php if ($bal !== null && $bal > 0.5): ?><br><span class="small danger-text">Balance <?= h(cur($bal, $b['cur'])) ?></span><?php endif; ?></div></td>
    </tr>
  <?php endforeach; ?></tbody></table></div>
<?php endif; ?>

<div class="modal" id="addModal" hidden <?= input('add') || $lead ? 'data-autoopen' : '' ?>>
  <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="addT">
  <div class="modal-head"><h2 id="addT">New booking</h2><button type="button" class="ib" data-modal-close aria-label="Close"><?= icon('x', 22) ?></button></div>
  <div class="modal-body"><form method="post" class="form">
    <?= csrf_field() ?><input type="hidden" name="lead_id" value="<?= (int) ($lead['id'] ?? 0) ?>">
    <?php if ($lead): ?><p class="notice">From WhatsApp lead: <b><?= h($lead['name'] ?: 'Visitor') ?></b> — <?= h($lead['item'] ?: 'General enquiry') ?><?= $lead['travel_date'] ? ' · ' . h($lead['travel_date']) : '' ?></p><?php endif; ?>
    <label>Existing client<select name="client_id" data-client-pick><option value="">— New client (fill in below) —</option><?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>"><?= h($c['name'] . ($c['phone'] ? ' · ' . $c['phone'] : '')) ?></option><?php endforeach; ?></select></label>
    <fieldset class="newclient"><legend>New client</legend><div class="grid2">
      <label>Name<input name="c_name" value="<?= h($lead['name'] ?? '') ?>" maxlength="160"></label>
      <label>Phone / WhatsApp<input name="c_phone" maxlength="40"></label>
      <label>Email<input name="c_email" type="email" value="<?= h($lead['email'] ?? '') ?>"></label>
      <label>Country<input name="c_country" maxlength="80"></label>
    </div></fieldset>
    <label>Trip title<input name="title" maxlength="200" value="<?= h($lead['item'] ?? '') ?>" placeholder="e.g. 5-day Mara & Naivasha family safari"></label>
    <div class="grid2">
      <label>Start date<input type="date" name="start_date"></label>
      <label>End date<input type="date" name="end_date"></label>
      <label>Adults<input type="number" name="adults" min="1" max="99" value="<?= max(1, (int) ($lead['travellers'] ?? 2)) ?>"></label>
      <label>Children<input type="number" name="children" min="0" max="99" value="0"></label>
    </div>
    <label>Pricing category<select name="residency"><?php foreach (RESIDENCY as $k => $l): ?><option value="<?= $k ?>" <?= $k === 'non_resident' ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
    <label>Guest names <span class="opt">(for vouchers, one per line)</span><textarea name="guests" rows="2"></textarea></label>
    <label>Notes<textarea name="notes" rows="2"><?= h(trim(($lead['travel_date'] ?? '') ? 'Travel date given: ' . $lead['travel_date'] . "\n" . ($lead['message'] ?? '') : ($lead['message'] ?? ''))) ?></textarea></label>
    <div class="actions"><button class="btn"><?= icon('check', 18) ?> Create booking</button><button type="button" class="btn ghost" data-modal-close>Cancel</button></div>
  </form></div></div>
</div>
<?php admin_footer();
