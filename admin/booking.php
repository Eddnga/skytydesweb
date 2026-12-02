<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('admin');
$id = (int) input('id');
$b = row('SELECT * FROM bookings WHERE id = ?', [$id]);
if (!$b) { flash('error', 'Booking not found.'); redirect('admin/bookings.php'); }
$self = 'admin/booking.php?id=' . $id;
$client = $b['client_id'] ? row('SELECT * FROM clients WHERE id = ?', [$b['client_id']]) : null;
$note = fn(string $what, array $more = []) => audit($what, 'bookings', $id, ['name' => $b['ref'] . ($client ? ' — ' . $client['name'] : ''), 'type' => 'booking'] + $more);

if (is_post()) {
    csrf_check();
    $do = input('do');

    if ($do === 'update') {
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('start_date')) ? input('start_date') : null;
        $end = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('end_date')) ? input('end_date') : null;
        $cid = (int) input('client_id');
        update('bookings', $id, [
            'title' => mb_substr(input('title'), 0, 200) ?: $b['title'], 'client_id' => $cid && val('SELECT COUNT(*) FROM clients WHERE id = ?', [$cid]) ? $cid : $b['client_id'],
            'start_date' => $start, 'end_date' => $end, 'adults' => max(1, min(99, (int) input('adults'))), 'children' => max(0, min(99, (int) input('children'))),
            'residency' => isset(RESIDENCY[input('residency')]) ? input('residency') : $b['residency'], 'guests' => mb_substr(input('guests'), 0, 2000) ?: null,
            'status' => isset(BOOKING_STATUS[input('status')]) ? input('status') : $b['status'], 'notes' => mb_substr(input('notes'), 0, 4000) ?: null, 'updated_at' => now(),
        ]);
        $note('update', ['changed' => ['booking details']]);
        flash('ok', 'Booking updated.');
    }

    if ($do === 'new_quote') {
        $vatOn = bsetting('vat_registered', '0') === '1';
        $qid = insert('billing_docs', [
            'type' => 'quote', 'number' => next_number('quote'), 'booking_id' => $id, 'currency' => bsetting('currency', 'USD'),
            'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', time() + (int) bsetting('quote_days', '14') * 86400), 'status' => 'draft',
            'markup' => (float) bsetting('markup', '20'), 'discount' => 0, 'vat_mode' => $vatOn ? bsetting('vat_mode', 'exclusive') : 'none',
            'vat_rate' => (float) bsetting('vat_rate', '16'), 'terms' => bsetting('quote_terms', default_terms('quote')),
            'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        recalc_doc($qid);
        q("UPDATE bookings SET status = 'quoted' WHERE id = ? AND status = 'enquiry'", [$id]);
        audit('create', 'billing_docs', $qid, ['name' => (string) val('SELECT number FROM billing_docs WHERE id = ?', [$qid]) . ' for ' . $b['ref'], 'type' => 'quotation']);
        redirect('admin/doc.php?id=' . $qid);
    }

    if ($do === 'payment') {
        $inv = row("SELECT * FROM billing_docs WHERE id = ? AND booking_id = ? AND type = 'invoice'", [(int) input('doc_id'), $id]);
        $amount = round((float) str_replace(',', '', input('amount')), 2);
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', input('paid_on')) ? input('paid_on') : date('Y-m-d');
        if (!$inv || $amount <= 0) flash('error', 'Choose the invoice and enter an amount.');
        else {
            $pid = insert('payments', ['doc_id' => $inv['id'], 'amount' => $amount, 'currency' => input('currency') === 'KES' ? 'KES' : (input('currency') === 'USD' ? 'USD' : $inv['currency']),
                'method' => isset(PAY_METHODS[input('method')]) ? input('method') : 'other', 'reference' => mb_substr(input('reference'), 0, 80) ?: null,
                'paid_on' => $date, 'note' => mb_substr(input('pnote'), 0, 255) ?: null, 'receipt_no' => next_number('receipt'), 'created_by' => $me['id'], 'created_at' => now()]);
            refresh_invoice_status((int) $inv['id']);
            audit('payment', 'payments', $pid, ['name' => $inv['number'], 'amount' => cur($amount, input('currency') ?: $inv['currency']), 'via' => PAY_METHODS[input('method')] ?? 'Other']);
            flash('ok', 'Payment recorded and receipt created.');
        }
    }
    if ($do === 'send') {
        $t = (string) input('t'); $sid = (int) input('sid');
        $si = in_array($t, ['quote', 'invoice', 'receipt', 'voucher'], true) ? share_info($t, $sid) : null;
        if (!$si || $si['booking_id'] !== $id) flash('error', 'Document not found.');
        elseif ($err = send_doc_email($t, $sid)) flash('error', $err);
        else flash('ok', ucfirst($si['what']) . ' ' . $si['number'] . ' emailed to ' . $si['email'] . '.');
        redirect($self);
    }
    if ($do === 'del_payment') {
        require_delete('admin/booking.php?id=' . $id);
        $p = row('SELECT p.*, d.number FROM payments p JOIN billing_docs d ON d.id = p.doc_id WHERE p.id = ? AND d.booking_id = ?', [(int) input('pid'), $id]);
        if ($p) {
            q('DELETE FROM payments WHERE id = ?', [$p['id']]);
            q("UPDATE billing_docs SET status = 'issued' WHERE id = ? AND status IN ('paid','partial')", [$p['doc_id']]);
            refresh_invoice_status((int) $p['doc_id']);
            audit('delete', 'payments', (int) $p['id'], ['name' => $p['number'] . ' · ' . cur($p['amount'], $p['currency']), 'type' => 'payment']);
            flash('ok', 'Payment removed.');
        }
    }

    if ($do === 'vouchers') {
        // from the latest active invoice, else the accepted (or latest) quote
        $src = row("SELECT * FROM billing_docs WHERE booking_id = ? AND type = 'invoice' AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", [$id])
            ?: row("SELECT * FROM billing_docs WHERE booking_id = ? AND type = 'quote' ORDER BY (status = 'accepted') DESC, id DESC LIMIT 1", [$id]);
        if (!$src) { flash('error', 'Make a quote or invoice first — vouchers are built from its services.'); redirect($self); }
        $lines = doc_lines((int) $src['id']);
        q('DELETE FROM vouchers WHERE booking_id = ?', [$id]);
        $all = [];
        $groups = [];
        foreach ($lines as $l) {
            $all[] = '• ' . $l['description'] . ($l['detail'] ? ' — ' . $l['detail'] : '');
            if (in_array($l['kind'], ['hotel', 'transport'], true) && $l['ref_id']) $groups[$l['kind'] . ':' . $l['ref_id']][] = $l;
        }
        $mk = function (array $v) use ($id, $me) {
            return insert('vouchers', $v + ['number' => next_number('voucher'), 'booking_id' => $id, 'status' => 'issued', 'created_by' => $me['id'], 'created_at' => now(), 'updated_at' => now()]);
        };
        $mk(['kind' => 'client', 'supplier_name' => null, 'date_from' => $b['start_date'], 'date_to' => $b['end_date'], 'services' => implode("\n", $all)]);
        $n = 1;
        foreach ($groups as $key => $ls) {
            [$kind, $ref] = explode(':', $key);
            $sup = $kind === 'hotel' ? row('SELECT name, contact, phone, email FROM hotels WHERE id = ?', [(int) $ref]) : row('SELECT COALESCE(provider, name) name, phone, email FROM transport WHERE id = ?', [(int) $ref]);
            $from = min(array_filter(array_column($ls, 'date_from')) ?: [$b['start_date']]);
            $to = max(array_filter(array_column($ls, 'date_to')) ?: [$b['end_date']]);
            $mk(['kind' => 'supplier', 'supplier_kind' => $kind, 'supplier_id' => (int) $ref, 'supplier_name' => $sup['name'] ?? $ls[0]['description'],
                'supplier_contact' => trim(implode(' · ', array_filter([$sup['contact'] ?? '', $sup['phone'] ?? '', $sup['email'] ?? ''])) ?: '') ?: null,
                'date_from' => $from, 'date_to' => $to, 'services' => implode("\n", array_map(fn($l) => '• ' . $l['description'] . ($l['detail'] ? ' — ' . $l['detail'] : ''), $ls))]);
            $n++;
        }
        $note('vouchers', ['note' => "$n voucher(s) from " . $src['number']]);
        flash('ok', "$n voucher" . ($n > 1 ? 's' : '') . ' created (1 for the client, ' . ($n - 1) . ' for suppliers). Check them, then print or send.');
    }
    if ($do === 'voucher_save') {
        $v = row('SELECT * FROM vouchers WHERE id = ? AND booking_id = ?', [(int) input('vid'), $id]);
        if ($v) {
            update('vouchers', (int) $v['id'], ['supplier_name' => mb_substr(input('supplier_name'), 0, 160) ?: $v['supplier_name'], 'supplier_contact' => mb_substr(input('supplier_contact'), 0, 255) ?: null,
                'date_from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', input('date_from')) ? input('date_from') : $v['date_from'],
                'date_to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', input('date_to')) ? input('date_to') : $v['date_to'],
                'services' => mb_substr(input('services'), 0, 6000), 'notes' => mb_substr(input('vnotes'), 0, 2000) ?: null,
                'status' => in_array(input('vstatus'), ['issued', 'cancelled'], true) ? input('vstatus') : $v['status'], 'updated_at' => now()]);
            audit('update', 'vouchers', (int) $v['id'], ['name' => $v['number'], 'type' => 'voucher']);
            flash('ok', 'Voucher ' . $v['number'] . ' saved.');
        }
    }
    if ($do === 'delete') require_delete('admin/booking.php?id=' . $id);
    if ($do === 'delete' && !(int) val("SELECT COUNT(*) FROM billing_docs WHERE booking_id = ? AND type = 'invoice'", [$id])) {
        foreach (rows('SELECT id FROM billing_docs WHERE booking_id = ?', [$id]) as $d) q('DELETE FROM billing_lines WHERE doc_id = ?', [$d['id']]);
        q('DELETE FROM billing_docs WHERE booking_id = ?', [$id]);
        q('DELETE FROM vouchers WHERE booking_id = ?', [$id]);
        q('DELETE FROM bookings WHERE id = ?', [$id]);
        $note('delete');
        flash('ok', 'Booking deleted.');
        redirect('admin/bookings.php');
    }
    redirect($self);
}

/** "Send" menu for one document: view online, email, WhatsApp, copy link, print. */
$sendMenu = function (string $t, int $sid) {
    $si = share_info($t, $sid);
    if (!$si) return '';
    $who = $si['to_supplier'] ? 'supplier' : 'client';
    $o = '<details class="send"><summary class="btn ghost sm">' . icon('send', 16) . ' Send</summary><div class="send-pop">';
    $o .= '<a href="' . h($si['link']) . '" target="_blank" rel="noopener">' . icon('eye', 16) . ' View online (client page)</a>';
    if ($si['email']) $o .= '<form method="post">' . csrf_field() . '<input type="hidden" name="do" value="send"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="sid" value="' . $sid . '"><button>' . icon('mail', 16) . ' Email to ' . h($si['email']) . '</button></form>';
    else $o .= '<span class="off">' . icon('mail', 16) . ' Email — add the ' . $who . '\'s email first</span>';
    if ($si['wa']) $o .= '<a href="' . h($si['wa']) . '" target="_blank" rel="noopener">' . icon('chat', 16) . ' WhatsApp to ' . h($si['phone']) . '</a>';
    else $o .= '<span class="off">' . icon('chat', 16) . ' WhatsApp — add the ' . $who . '\'s phone first</span>';
    $o .= '<button type="button" data-copy="' . h($si['link']) . '">' . icon('file', 16) . ' Copy link</button>';
    $o .= '<button type="button" data-copy="' . h($si['wa_text']) . '">' . icon('chat', 16) . ' Copy WhatsApp message</button>';
    $o .= '<a href="' . h(url('admin/print.php?t=' . $t . '&id=' . $sid)) . '" target="_blank" rel="noopener">' . icon('file', 16) . ' Print / save PDF</a>';
    return $o . '</div></details>';
};

$docs = rows('SELECT * FROM billing_docs WHERE booking_id = ? ORDER BY id', [$id]);
$quotes = array_values(array_filter($docs, fn($d) => $d['type'] === 'quote'));
$invoices = array_values(array_filter($docs, fn($d) => $d['type'] === 'invoice'));
$payments = rows('SELECT p.*, d.number inv FROM payments p JOIN billing_docs d ON d.id = p.doc_id WHERE d.booking_id = ? ORDER BY p.paid_on, p.id', [$id]);
$vouchers = rows('SELECT * FROM vouchers WHERE booking_id = ? ORDER BY (kind = \'client\') DESC, date_from, id', [$id]);
$clients = rows('SELECT id, name FROM clients ORDER BY name');
$activeInv = array_values(array_filter($invoices, fn($d) => $d['status'] !== 'cancelled'));
$nights = $b['start_date'] && $b['end_date'] ? (int) round((strtotime($b['end_date']) - strtotime($b['start_date'])) / 86400) : null;

admin_header($b['ref'] . ' · ' . $b['title'], 'bookings');
?>
<p><a href="<?= url('admin/bookings.php') ?>">← All bookings</a></p>
<div class="cols wide-first">
<section class="card">
  <div class="card-head"><h2><?= h($b['title']) ?></h2><span class="pill st-<?= h($b['status']) ?>"><?= h(BOOKING_STATUS[$b['status']] ?? $b['status']) ?></span></div>
  <dl class="facts">
    <div><dt>Client</dt><dd><?php if ($client): ?><a href="<?= url('admin/content.php?type=clients&action=edit&id=' . (int) $client['id']) ?>"><?= h($client['name']) ?></a><br><span class="small muted"><?= h(implode(' · ', array_filter([$client['phone'], $client['email'], $client['country']]))) ?></span><?php else: ?>—<?php endif; ?></dd></div>
    <div><dt>Travel</dt><dd><?= $b['start_date'] ? h(fdate($b['start_date']) . ' – ' . fdate($b['end_date'] ?: $b['start_date'])) . ($nights ? " · $nights night" . ($nights > 1 ? 's' : '') : '') : 'Dates to be confirmed' ?></dd></div>
    <div><dt>Guests</dt><dd><?= (int) $b['adults'] ?> adult<?= $b['adults'] > 1 ? 's' : '' ?><?= $b['children'] ? ', ' . (int) $b['children'] . ' child' . ($b['children'] > 1 ? 'ren' : '') : '' ?> · <?= h(RESIDENCY[$b['residency']] ?? '') ?></dd></div>
    <?php if ($b['guests']): ?><div><dt>Names</dt><dd style="white-space:pre-line"><?= h($b['guests']) ?></dd></div><?php endif; ?>
    <?php if ($b['notes']): ?><div><dt>Notes</dt><dd style="white-space:pre-line"><?= h($b['notes']) ?></dd></div><?php endif; ?>
  </dl>
  <div class="actions"><button type="button" class="btn ghost sm" data-modal-open="editModal"><?= icon('edit', 16) ?> Edit booking</button>
  <?php if ($client && $client['phone']): ?><a class="btn ghost sm" href="<?= h(wa_share_link($client['phone'], 'Hi ' . explode(' ', $client['name'])[0] . ', ')) ?>" target="_blank" rel="noopener"><?= icon('chat', 16) ?> WhatsApp client</a><?php endif; ?></div>
</section>

<section class="card money">
  <h2 class="card-title">Money</h2>
  <?php if ($activeInv): $inv = end($activeInv); $paid = paid_total((int) $inv['id']); $bal = (float) $inv['total'] - $paid; $dep = $inv['deposit_pct'] ? (float) $inv['total'] * (float) $inv['deposit_pct'] / 100 : 0; ?>
    <dl class="facts"><div><dt>Invoice total</dt><dd><b><?= h(cur($inv['total'], $inv['currency'])) ?></b></dd></div>
    <div><dt>Paid</dt><dd><?= h(cur($paid, $inv['currency'])) ?></dd></div>
    <div><dt>Balance</dt><dd class="<?= $bal > 0.5 ? 'danger-text' : '' ?>"><b><?= h(cur(max(0, $bal), $inv['currency'])) ?></b></dd></div>
    <?php if ($dep && $paid < $dep): ?><div><dt>Deposit due</dt><dd><?= h(cur($dep - $paid, $inv['currency'])) ?> (<?= (float) $inv['deposit_pct'] ?>%)</dd></div><?php endif; ?>
    <div><dt>Profit</dt><dd class="muted"><?= h(cur((float) $inv['total'] - (float) $inv['vat'] - (float) $inv['cost'], $inv['currency'])) ?> (private)</dd></div></dl>
  <?php elseif ($quotes): $lq = end($quotes); ?>
    <p>Latest quote <b><?= h($lq['number']) ?></b>: <?= h(cur($lq['total'], $lq['currency'])) ?>.</p><p class="muted small">When the client accepts, open the quote and click “Convert to invoice”.</p>
  <?php else: ?><p class="muted">No quote yet.</p><?php endif; ?>
</section>
</div>

<section class="card table-wrap">
  <div class="card-head"><h2>Quotations</h2><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="new_quote"><button class="btn sm"><?= icon('plus', 16) ?> New quote</button></form></div>
  <?php if (!$quotes): ?><p class="empty">No quotes yet — click “New quote” and add hotels, transport and park fees from your price list.</p><?php else: ?>
  <table class="table"><thead><tr><th>Number</th><th>Date</th><th>Valid until</th><th>Status</th><th class="right">Total</th><th></th></tr></thead><tbody>
  <?php foreach ($quotes as $d): ?><tr><td data-l="Number"><a href="<?= url('admin/doc.php?id=' . (int) $d['id']) ?>"><b><?= h($d['number']) ?></b></a></td><td data-l="Date"><?= h(fdate($d['issue_date'])) ?></td><td data-l="Valid until"><?= h(fdate($d['due_date'])) ?></td>
  <td data-l="Status"><span class="pill st-<?= h($d['status']) ?>"><?= h(DOC_STATUS['quote'][$d['status']] ?? $d['status']) ?></span></td><td data-l="Total" class="right"><?= h(cur($d['total'], $d['currency'])) ?></td>
  <td class="right nowrap"><a class="btn ghost sm" href="<?= url('admin/doc.php?id=' . (int) $d['id']) ?>">Open</a> <?= $sendMenu('quote', (int) $d['id']) ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?>
</section>

<section class="card table-wrap">
  <div class="card-head"><h2>Invoices</h2></div>
  <?php if (!$invoices): ?><p class="empty">No invoice yet. Open the accepted quote and click “Convert to invoice”.</p><?php else: ?>
  <table class="table"><thead><tr><th>Number</th><th>Date</th><th>Due</th><th>Status</th><th class="right">Total</th><th class="right">Paid</th><th></th></tr></thead><tbody>
  <?php foreach ($invoices as $d): ?><tr><td data-l="Number"><div class="cv"><a href="<?= url('admin/doc.php?id=' . (int) $d['id']) ?>"><b><?= h($d['number']) ?></b></a><?= $d['etims_no'] ? '<br><span class="small muted">eTIMS ' . h($d['etims_no']) . '</span>' : '' ?></div></td><td data-l="Date"><?= h(fdate($d['issue_date'])) ?></td><td data-l="Due"><?= h(fdate($d['due_date'])) ?></td>
  <td data-l="Status"><span class="pill st-<?= h($d['status']) ?>"><?= h(DOC_STATUS['invoice'][$d['status']] ?? $d['status']) ?></span></td><td data-l="Total" class="right"><?= h(cur($d['total'], $d['currency'])) ?></td><td data-l="Paid" class="right"><?= h(cur(paid_total((int) $d['id']), $d['currency'])) ?></td>
  <td class="right nowrap"><a class="btn ghost sm" href="<?= url('admin/doc.php?id=' . (int) $d['id']) ?>">Open</a> <?= $sendMenu('invoice', (int) $d['id']) ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?>
</section>

<section class="card table-wrap">
  <div class="card-head"><h2>Payments</h2><?php if ($activeInv): ?><button type="button" class="btn sm" data-modal-open="payModal"><?= icon('plus', 16) ?> Record payment</button><?php endif; ?></div>
  <?php if (!$payments): ?><p class="empty"><?= $activeInv ? 'No payments yet.' : 'Payments are recorded against an invoice.' ?></p><?php else: ?>
  <table class="table"><thead><tr><th>Date</th><th>Invoice</th><th>Method</th><th>Reference</th><th class="right">Amount</th><th></th></tr></thead><tbody>
  <?php foreach ($payments as $p): ?><tr><td data-l="Date"><?= h(fdate($p['paid_on'])) ?></td><td data-l="Invoice"><?= h($p['inv']) ?></td><td data-l="Method"><?= h(PAY_METHODS[$p['method']] ?? $p['method']) ?></td><td data-l="Reference"><?= h((string) $p['reference']) ?></td><td data-l="Amount" class="right"><?= h(cur($p['amount'], $p['currency'])) ?></td>
  <td class="right nowrap"><span class="small muted"><?= h((string) $p['receipt_no']) ?></span> <?= $sendMenu('receipt', (int) $p['id']) ?>
  <?php if (can_delete()): ?><form method="post" class="inline" data-confirm="Remove this payment?"><?= csrf_field() ?><input type="hidden" name="do" value="del_payment"><input type="hidden" name="pid" value="<?= (int) $p['id'] ?>"><button class="ib danger" aria-label="Remove payment"><?= icon('x', 16) ?></button></form><?php endif; ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?>
</section>

<section class="card table-wrap">
  <div class="card-head"><h2>Vouchers</h2><?php if ($docs): ?><form method="post" class="inline" <?= $vouchers ? 'data-confirm="Rebuild all vouchers from the latest invoice/quote? Edits to the current vouchers will be lost."' : '' ?>><?= csrf_field() ?><input type="hidden" name="do" value="vouchers"><button class="btn sm"><?= icon('file', 16) ?> <?= $vouchers ? 'Rebuild vouchers' : 'Create vouchers' ?></button></form><?php endif; ?></div>
  <?php if (!$vouchers): ?><p class="empty">One client voucher plus one per hotel and transport supplier are built from the invoice (or accepted quote).</p><?php else: ?>
  <table class="table"><thead><tr><th>Number</th><th>For</th><th>Dates</th><th>Status</th><th></th></tr></thead><tbody>
  <?php foreach ($vouchers as $v): ?><tr><td data-l="Number"><b><?= h($v['number']) ?></b></td><td data-l="For"><div class="cv"><?= $v['kind'] === 'client' ? '<span class="pill">Client</span> ' . h($client['name'] ?? '') : h((string) $v['supplier_name']) ?></div></td>
  <td data-l="Dates" class="nowrap"><?= h(fdate($v['date_from'], 'j M') . ($v['date_to'] && $v['date_to'] !== $v['date_from'] ? ' – ' . fdate($v['date_to'], 'j M Y') : '')) ?></td><td data-l="Status"><?= $v['status'] === 'cancelled' ? '<span class="pill warn">Cancelled</span>' : '<span class="pill ok">Issued</span>' ?></td>
  <td class="right nowrap"><button type="button" class="btn ghost sm" data-modal-open="v<?= (int) $v['id'] ?>"><?= icon('edit', 16) ?> Edit</button> <?= $sendMenu('voucher', (int) $v['id']) ?>
  </td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?>
</section>

<?php if (!$invoices && can_delete()): ?><form method="post" data-confirm="Delete this booking and its quotes and vouchers?"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><button class="btn ghost sm danger-text">Delete booking</button></form><?php endif; ?>

<?php foreach ($vouchers as $v): ?>
<div class="modal" id="v<?= (int) $v['id'] ?>" hidden><div class="modal-box" role="dialog" aria-modal="true"><div class="modal-head"><h2>Voucher <?= h($v['number']) ?></h2><button type="button" class="ib" data-modal-close aria-label="Close"><?= icon('x', 22) ?></button></div>
<div class="modal-body"><form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="voucher_save"><input type="hidden" name="vid" value="<?= (int) $v['id'] ?>">
  <?php if ($v['kind'] === 'supplier'): ?><div class="grid2"><label>Supplier<input name="supplier_name" value="<?= h((string) $v['supplier_name']) ?>"></label><label>Supplier contact<input name="supplier_contact" value="<?= h((string) $v['supplier_contact']) ?>"></label></div><?php endif; ?>
  <div class="grid2"><label>From<input type="date" name="date_from" value="<?= h((string) $v['date_from']) ?>"></label><label>To<input type="date" name="date_to" value="<?= h((string) $v['date_to']) ?>"></label></div>
  <label>Services<textarea name="services" rows="6"><?= h((string) $v['services']) ?></textarea></label>
  <label>Notes for this voucher<textarea name="vnotes" rows="2" placeholder="e.g. Room 2 × double, 1 × twin; dietary: vegetarian"><?= h((string) $v['notes']) ?></textarea></label>
  <label>Status<select name="vstatus"><option value="issued" <?= $v['status'] === 'issued' ? 'selected' : '' ?>>Issued</option><option value="cancelled" <?= $v['status'] === 'cancelled' ? 'selected' : '' ?>>Cancelled</option></select></label>
  <div class="actions"><button class="btn"><?= icon('check', 18) ?> Save voucher</button></div></form></div></div></div>
<?php endforeach; ?>

<?php if ($activeInv): $inv = end($activeInv); ?>
<div class="modal" id="payModal" hidden><div class="modal-box" role="dialog" aria-modal="true"><div class="modal-head"><h2>Record a payment</h2><button type="button" class="ib" data-modal-close aria-label="Close"><?= icon('x', 22) ?></button></div>
<div class="modal-body"><form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="payment">
  <label>Invoice<select name="doc_id"><?php foreach ($activeInv as $d): ?><option value="<?= (int) $d['id'] ?>" selected><?= h($d['number'] . ' · ' . cur($d['total'], $d['currency']) . ' · balance ' . cur(max(0, (float) $d['total'] - paid_total((int) $d['id'])), $d['currency'])) ?></option><?php endforeach; ?></select></label>
  <div class="grid2"><label>Amount<input name="amount" inputmode="decimal" required value="<?= h((string) round(max(0, (float) $inv['total'] - paid_total((int) $inv['id'])), 2)) ?>"></label>
  <label>Currency<select name="currency"><option <?= $inv['currency'] === 'USD' ? 'selected' : '' ?>>USD</option><option <?= $inv['currency'] === 'KES' ? 'selected' : '' ?>>KES</option></select></label>
  <label>Method<select name="method"><?php foreach (PAY_METHODS as $k => $l): ?><option value="<?= $k ?>"><?= h($l) ?></option><?php endforeach; ?></select></label>
  <label>Date received<input type="date" name="paid_on" value="<?= date('Y-m-d') ?>"></label></div>
  <label>Reference <span class="opt">(M-Pesa code, bank ref)</span><input name="reference" maxlength="80" placeholder="e.g. SLK4H7XQ2P"></label>
  <label>Note <span class="opt">(optional)</span><input name="pnote" maxlength="255" placeholder="Deposit"></label>
  <p class="hint">Payments in the other currency are converted at the rate in Billing settings (1 USD = <?= h((string) usd_rate()) ?> KES).</p>
  <div class="actions"><button class="btn"><?= icon('check', 18) ?> Save payment</button></div></form></div></div></div>
<?php endif; ?>

<div class="modal" id="editModal" hidden><div class="modal-box" role="dialog" aria-modal="true"><div class="modal-head"><h2>Edit booking</h2><button type="button" class="ib" data-modal-close aria-label="Close"><?= icon('x', 22) ?></button></div>
<div class="modal-body"><form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="do" value="update">
  <label>Trip title<input name="title" value="<?= h($b['title']) ?>" maxlength="200"></label>
  <label>Client<select name="client_id"><?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === (int) $b['client_id'] ? 'selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select></label>
  <div class="grid2"><label>Start date<input type="date" name="start_date" value="<?= h((string) $b['start_date']) ?>"></label><label>End date<input type="date" name="end_date" value="<?= h((string) $b['end_date']) ?>"></label>
  <label>Adults<input type="number" name="adults" min="1" max="99" value="<?= (int) $b['adults'] ?>"></label><label>Children<input type="number" name="children" min="0" max="99" value="<?= (int) $b['children'] ?>"></label></div>
  <div class="grid2"><label>Pricing category<select name="residency"><?php foreach (RESIDENCY as $k => $l): ?><option value="<?= $k ?>" <?= $k === $b['residency'] ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
  <label>Status<select name="status"><?php foreach (BOOKING_STATUS as $k => $l): ?><option value="<?= $k ?>" <?= $k === $b['status'] ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label></div>
  <label>Guest names <span class="opt">(one per line — printed on vouchers)</span><textarea name="guests" rows="3"><?= h((string) $b['guests']) ?></textarea></label>
  <label>Notes<textarea name="notes" rows="3"><?= h((string) $b['notes']) ?></textarea></label>
  <div class="actions"><button class="btn"><?= icon('check', 18) ?> Save</button></div></form></div></div></div>
<?php admin_footer();
