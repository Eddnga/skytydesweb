<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('admin');
$id = (int) input('id');
$d = row('SELECT * FROM billing_docs WHERE id = ?', [$id]);
if (!$d) { flash('error', 'Document not found.'); redirect('admin/bookings.php'); }
$b = row('SELECT * FROM bookings WHERE id = ?', [$d['booking_id']]);
$client = $b['client_id'] ? row('SELECT * FROM clients WHERE id = ?', [$b['client_id']]) : null;
$self = 'admin/doc.php?id=' . $id;
$isQuote = $d['type'] === 'quote';
$label = $isQuote ? 'Quotation' : 'Invoice';
$cur = $d['currency'];
$res = $b['residency'];
$mk = 1 + (float) $d['markup'] / 100;
$nextSort = fn() => (int) val('SELECT COALESCE(MAX(sort), 0) + 10 FROM billing_lines WHERE doc_id = ?', [$id]);
$tripDays = $b['start_date'] && $b['end_date'] ? max(1, (int) round((strtotime($b['end_date']) - strtotime($b['start_date'])) / 86400) + 1) : 1;
$log = fn(string $what, array $more = []) => audit($what, 'billing_docs', $id, ['name' => $d['number'] . ' (' . $b['ref'] . ')', 'type' => mb_strtolower($label)] + $more);
$date = fn(string $k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', input($k)) ? input($k) : null;

if (is_post()) {
    csrf_check();
    $do = input('do');

    if ($do === 'save') {
        // header
        $newCur = in_array(input('currency'), ['KES', 'USD'], true) ? input('currency') : $cur;
        if ($newCur !== $cur) {
            foreach (doc_lines($id) as $l) q('UPDATE billing_lines SET unit_price = ?, cost = ? WHERE id = ?', [round(fx((float) $l['unit_price'], $cur, $newCur), 2), round(fx((float) $l['cost'], $cur, $newCur), 2), $l['id']]);
            $discount = round(fx((float) str_replace(',', '', input('discount')), $cur, $newCur), 2);
        } else $discount = round((float) str_replace(',', '', input('discount')), 2);
        update('billing_docs', $id, [
            'currency' => $newCur, 'issue_date' => $date('issue_date') ?: $d['issue_date'], 'due_date' => $date('due_date'),
            'markup' => max(0, min(500, (float) input('markup'))), 'discount' => max(0, $discount),
            'vat_mode' => in_array(input('vat_mode'), ['none', 'exclusive', 'inclusive'], true) ? input('vat_mode') : 'none',
            'vat_rate' => max(0, min(50, (float) input('vat_rate', '16'))), 'deposit_pct' => $isQuote ? null : max(0, min(100, (float) input('deposit_pct'))),
            'etims_no' => $isQuote ? null : (mb_substr(input('etims_no'), 0, 60) ?: null),
            'notes' => mb_substr(input('notes'), 0, 4000) ?: null, 'terms' => mb_substr(input('terms'), 0, 4000) ?: null, 'updated_at' => now(),
        ]);
        // lines
        foreach ((array) ($_POST['l_id'] ?? []) as $i => $lid) {
            $lid = (int) $lid;
            if (!$lid || !val('SELECT COUNT(*) FROM billing_lines WHERE id = ? AND doc_id = ?', [$lid, $id])) continue;
            if (!empty($_POST['l_del'][$i])) { q('DELETE FROM billing_lines WHERE id = ?', [$lid]); continue; }
            q('UPDATE billing_lines SET description = ?, detail = ?, qty = ?, unit_price = ?, sort = ? WHERE id = ?', [
                mb_substr(trim((string) ($_POST['l_desc'][$i] ?? '')), 0, 255) ?: 'Item', mb_substr(trim((string) ($_POST['l_detail'][$i] ?? '')), 0, 1000) ?: null,
                max(0, round((float) str_replace(',', '', (string) ($_POST['l_qty'][$i] ?? '1')), 2)), round((float) str_replace(',', '', (string) ($_POST['l_price'][$i] ?? '0')), 2),
                (int) ($_POST['l_sort'][$i] ?? 0), $lid]);
        }
        if ($newCur !== $cur) $log('update', ['changed' => ["currency $cur → $newCur"]]);
        recalc_doc($id);
        if (input('then') === '') { $log('update', ['changed' => ['document details / lines']]); flash('ok', $label . ' saved.'); }
        if (input('then') === 'print') redirect('admin/print.php?t=' . $d['type'] . '&id=' . $id);
        redirect($self);
    }

    if ($do === 'add_custom') {
        insert('billing_lines', ['doc_id' => $id, 'sort' => $nextSort(), 'kind' => 'custom', 'description' => mb_substr(input('c_desc'), 0, 255) ?: 'Item',
            'detail' => mb_substr(input('c_detail'), 0, 1000) ?: null, 'qty' => max(0, (float) input('c_qty', '1')), 'unit_price' => round((float) str_replace(',', '', input('c_price')), 2), 'cost' => round((float) str_replace(',', '', input('c_cost')), 2)]);
        recalc_doc($id);
        flash('ok', 'Line added.');
    }

    if ($do === 'add_hotel') {
        $in = $date('h_in') ?: ($b['start_date'] ?: date('Y-m-d'));
        $p = price_hotel((int) input('h_id'), $in, (int) input('h_nights', '1'), max(0, (int) input('h_sharing')), max(0, (int) input('h_single')), max(0, (int) input('h_children')), $res, $cur);
        if (!$p['ok']) flash('error', $p['error']);
        else {
            $sell = round($p['net'] * $mk, 2);
            insert('billing_lines', ['doc_id' => $id, 'sort' => $nextSort(), 'kind' => 'hotel', 'ref_id' => (int) input('h_id'), 'description' => $p['hotel']['name'],
                'detail' => $p['detail'], 'date_from' => $in, 'date_to' => date('Y-m-d', strtotime($in . ' +' . $p['nights'] . ' day')),
                'qty' => 1, 'unit_price' => $sell, 'cost' => $p['net']]);
            recalc_doc($id);
            flash('ok', $p['hotel']['name'] . ' added: ' . cur($sell, $cur) . ' (net ' . cur($p['net'], $cur) . ').');
        }
    }

    if ($do === 'add_transport') {
        $qty = max(0.5, (float) input('t_qty', '1'));
        $p = price_transport((int) input('t_id'), $qty, $cur);
        if (!$p['ok']) flash('error', $p['error']);
        else {
            $sell = round($p['unit'] * $mk, 2);
            insert('billing_lines', ['doc_id' => $id, 'sort' => $nextSort(), 'kind' => 'transport', 'ref_id' => (int) input('t_id'), 'description' => $p['item']['name'],
                'detail' => $p['detail'], 'date_from' => $date('t_from') ?: $b['start_date'], 'date_to' => $b['end_date'], 'qty' => $qty, 'unit_price' => $sell, 'cost' => round($p['unit'] * $qty, 2)]);
            recalc_doc($id);
            flash('ok', $p['item']['name'] . ' added.');
        }
    }

    if ($do === 'add_extra') {
        $p = price_extra((int) input('x_id'), max(0, (int) input('x_adults')), max(0, (int) input('x_children')), max(1, (float) input('x_days', '1')), $res, $cur);
        if (!$p['ok']) flash('error', $p['error']);
        else {
            $sell = round($p['unit'] * $mk, 2);
            insert('billing_lines', ['doc_id' => $id, 'sort' => $nextSort(), 'kind' => 'extra', 'ref_id' => (int) input('x_id'), 'description' => $p['item']['name'],
                'detail' => $p['detail'], 'date_from' => $date('x_from') ?: $b['start_date'], 'qty' => $p['qty'], 'unit_price' => $sell, 'cost' => round($p['unit'] * $p['qty'], 2)]);
            recalc_doc($id);
            flash('ok', $p['item']['name'] . ' added.');
        }
    }

    if ($do === 'remarkup') {
        foreach (doc_lines($id) as $l) {
            if ($l['kind'] === 'custom' || (float) $l['qty'] <= 0) continue;
            q('UPDATE billing_lines SET unit_price = ? WHERE id = ?', [round((float) $l['cost'] * $mk / (float) $l['qty'], 2), $l['id']]);
        }
        recalc_doc($id);
        $log('update', ['changed' => ['markup re-applied (' . (float) $d['markup'] . '%)']]);
        flash('ok', 'Markup of ' . (float) $d['markup'] . '% re-applied to all price-list lines.');
    }

    if ($do === 'status') {
        $st = input('status');
        if (isset(DOC_STATUS[$d['type']][$st])) {
            update('billing_docs', $id, ['status' => $st, 'accepted_at' => $st === 'accepted' ? now() : $d['accepted_at'], 'sent_at' => $st === 'sent' ? now() : $d['sent_at'], 'updated_at' => now()]);
            if ($st === 'accepted') q("UPDATE bookings SET status = 'confirmed' WHERE id = ? AND status IN ('enquiry','quoted')", [$b['id']]);
            if (!$isQuote && in_array($st, ['issued', 'partial', 'paid'], true)) refresh_invoice_status($id);
            $log('status', ['from' => DOC_STATUS[$d['type']][$d['status']] ?? $d['status'], 'to' => DOC_STATUS[$d['type']][$st]]);
            flash('ok', $label . ' marked ' . mb_strtolower(DOC_STATUS[$d['type']][$st]) . '.');
        }
    }

    if ($do === 'invoice' && $isQuote) {
        $existing = val("SELECT id FROM billing_docs WHERE source_id = ? AND type = 'invoice' AND status <> 'cancelled'", [$id]);
        if ($existing) redirect('admin/doc.php?id=' . $existing);
        $iid = copy_doc($id, 'invoice');
        update('billing_docs', $id, ['status' => 'accepted', 'accepted_at' => $d['accepted_at'] ?: now()]);
        q("UPDATE bookings SET status = 'confirmed' WHERE id = ? AND status IN ('enquiry','quoted')", [$b['id']]);
        audit('create', 'billing_docs', $iid, ['name' => (string) val('SELECT number FROM billing_docs WHERE id = ?', [$iid]) . ' from ' . $d['number'], 'type' => 'invoice']);
        flash('ok', 'Invoice created from ' . $d['number'] . '. Check it, add the eTIMS number if you use eTIMS, then send it.');
        redirect('admin/doc.php?id=' . $iid);
    }

    if ($do === 'duplicate' && $isQuote) {
        $nid = copy_doc($id, 'quote');
        update('billing_docs', $nid, ['status' => 'draft', 'due_date' => date('Y-m-d', time() + (int) bsetting('quote_days', '14') * 86400)]);
        $log('duplicate');
        redirect('admin/doc.php?id=' . $nid);
    }

    if ($do === 'email') {
        if (!$client || !filter_var((string) $client['email'], FILTER_VALIDATE_EMAIL)) flash('error', 'Add an email address to the client first.');
        elseif (!mail_ready()) flash('error', 'Set up the mail server first (Dashboard → Emails).');
        elseif (!tpl_enabled($isQuote ? 'quote_send' : 'invoice_send')) flash('error', 'Sending ' . mb_strtolower($label) . 's by email is switched off in Dashboard → Emails.');
        else {
            $t = $isQuote ? 'quote_send' : 'invoice_send';
            [$s, $h, $txt] = render_email($t, $client['email'], $client['name'], ['number' => $d['number'], 'item' => $b['title'], 'total' => cur($d['total'], $cur),
                'button_url' => doc_link($d['type'], $id), 'button_label' => $isQuote ? 'View your quotation' : 'View your invoice']);
            $err = send_mail($client['email'], $s, $h, $txt, $t, null, false);
            if ($err) flash('error', 'Email failed: ' . $err);
            else {
                if ($d['status'] === 'draft') update('billing_docs', $id, ['status' => $isQuote ? 'sent' : 'issued', 'sent_at' => now()]);
                else update('billing_docs', $id, ['sent_at' => now()]);
                $log('sent', ['to' => $client['email'], 'via' => 'email']);
                flash('ok', $label . ' emailed to ' . $client['email'] . '.');
            }
        }
    }

    if ($do === 'delete') require_delete('admin/doc.php?id=' . $id);
    if ($do === 'delete' && ($d['status'] === 'draft' || ($isQuote && $d['status'] !== 'accepted')) && !(int) val('SELECT COUNT(*) FROM payments WHERE doc_id = ?', [$id])) {
        q('DELETE FROM billing_lines WHERE doc_id = ?', [$id]);
        q('DELETE FROM billing_docs WHERE id = ?', [$id]);
        $log('delete');
        flash('ok', $label . ' deleted.');
        redirect('admin/booking.php?id=' . $b['id']);
    }
    redirect($self);
}

$lines = doc_lines($id);
$t = recalc_doc($id);
$d = row('SELECT * FROM billing_docs WHERE id = ?', [$id]);
$hotels = rows('SELECT h.id, h.name, d.name dest, (SELECT MAX(date_to) FROM hotel_rates r WHERE r.hotel_id = h.id) until FROM hotels h LEFT JOIN destinations d ON d.id = h.destination_id WHERE h.active = 1 ORDER BY d.name, h.name');
$transport = rows('SELECT id, name, unit, currency, rate FROM transport WHERE active = 1 ORDER BY name');
$extras = rows('SELECT x.id, x.name, x.unit, d.name dest FROM extras x LEFT JOIN destinations d ON d.id = x.destination_id WHERE x.active = 1 ORDER BY d.name, x.name');
$paid = $isQuote ? 0 : paid_total($id);
$profit = (float) $d['total'] - (float) $d['vat'] - (float) $d['cost'];
$link = doc_link($d['type'], $id);
$nights = $b['start_date'] && $b['end_date'] ? max(1, (int) round((strtotime($b['end_date']) - strtotime($b['start_date'])) / 86400)) : 1;
$sharing = (int) $b['adults'] - ((int) $b['adults'] % 2);
$singles = (int) $b['adults'] % 2;
$waText = 'Hi ' . ($client ? explode(' ', $client['name'])[0] : '') . ', here is your SkyTydes ' . mb_strtolower($label) . ' ' . $d['number'] . ' for ' . $b['title'] . ' (' . cur($d['total'], $cur) . '): ' . $link;

admin_header($label . ' ' . $d['number'], 'bookings');
?>
<p><a href="<?= url('admin/booking.php?id=' . (int) $b['id']) ?>">← <?= h($b['ref'] . ' · ' . $b['title']) ?></a></p>
<div class="doc-top card">
  <div><span class="pill st-<?= h($d['status']) ?>"><?= h(DOC_STATUS[$d['type']][$d['status']] ?? $d['status']) ?></span> <b><?= h($label . ' ' . $d['number']) ?></b> for <?= h($client['name'] ?? '—') ?> · <?= (int) $b['adults'] ?> adult<?= $b['adults'] > 1 ? 's' : '' ?><?= $b['children'] ? ', ' . (int) $b['children'] . ' child' . ($b['children'] > 1 ? 'ren' : '') : '' ?> · <?= h(RESIDENCY[$res]) ?> rates</div>
  <div class="doc-actions">
    <a class="btn ghost sm" href="<?= url('admin/print.php?t=' . $d['type'] . '&id=' . $id) ?>" target="_blank" rel="noopener"><?= icon('eye', 16) ?> Preview / PDF</a>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="email"><button class="btn ghost sm" <?= $client && $client['email'] ? '' : 'disabled title="Client has no email"' ?>><?= icon('send', 16) ?> Email</button></form>
    <?php if ($client && $client['phone']): ?><a class="btn ghost sm" href="<?= h(wa_share_link($client['phone'], $waText)) ?>" target="_blank" rel="noopener"><?= icon('chat', 16) ?> WhatsApp</a><?php endif; ?>
    <button type="button" class="btn ghost sm" data-copy="<?= h($link) ?>"><?= icon('file', 16) ?> Copy client link</button>
    <?php if ($isQuote): ?>
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="invoice"><button class="btn sm"><?= icon('check', 16) ?> Convert to invoice</button></form>
    <?php endif; ?>
  </div>
</div>

<form method="post" class="form" id="docForm">
<?= csrf_field() ?><input type="hidden" name="do" value="save">
<section class="card table-wrap">
  <div class="card-head"><h2>Items</h2><span class="muted small">Prices shown to the client · <span class="nowrap">net cost &amp; profit are private</span></span></div>
  <?php if (!$lines): ?><p class="empty">No items yet — add hotels, transport and park fees from your price list below.</p><?php else: ?>
  <div class="rates-scroll"><table class="table lines">
    <thead><tr><th>#</th><th>Description</th><th class="right">Qty</th><th class="right">Unit price</th><th class="right">Amount</th><th class="right muted">Net cost</th><th></th></tr></thead><tbody>
    <?php foreach ($lines as $i => $l): ?>
      <tr><td><input type="hidden" name="l_id[<?= $i ?>]" value="<?= (int) $l['id'] ?>"><input class="sortbox" name="l_sort[<?= $i ?>]" value="<?= (int) $l['sort'] ?>" inputmode="numeric" aria-label="Order"></td>
      <td><input name="l_desc[<?= $i ?>]" value="<?= h($l['description']) ?>" maxlength="255" class="ldesc"><textarea name="l_detail[<?= $i ?>]" rows="1" class="ldetail" placeholder="Details shown under the item"><?= h((string) $l['detail']) ?></textarea></td>
      <td class="right"><input name="l_qty[<?= $i ?>]" value="<?= h(rtrim(rtrim((string) $l['qty'], '0'), '.')) ?>" inputmode="decimal" class="num"></td>
      <td class="right"><input name="l_price[<?= $i ?>]" value="<?= h(number_format((float) $l['unit_price'], 2, '.', '')) ?>" inputmode="decimal" class="num wide"></td>
      <td class="right nowrap"><?= h(number_format((float) $l['total'], 2)) ?></td>
      <td class="right muted small nowrap"><?= (float) $l['cost'] ? h(number_format((float) $l['cost'], 2)) : '—' ?></td>
      <td><label class="del" title="Remove"><input type="checkbox" name="l_del[<?= $i ?>]" value="1"> <?= icon('x', 14) ?></label></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
  <div class="totals">
    <div><span>Subtotal</span><b><?= h(cur($d['subtotal'], $cur)) ?></b></div>
    <?php if ((float) $d['discount']): ?><div><span>Discount</span><b>− <?= h(cur($d['discount'], $cur)) ?></b></div><?php endif; ?>
    <?php if ($d['vat_mode'] !== 'none'): ?><div><span>VAT <?= (float) $d['vat_rate'] ?>%<?= $d['vat_mode'] === 'inclusive' ? ' (included)' : '' ?></span><b><?= h(cur($d['vat'], $cur)) ?></b></div><?php endif; ?>
    <div class="grand"><span>Total</span><b><?= h(cur($d['total'], $cur)) ?></b></div>
    <?php if (!$isQuote): ?><div><span>Paid</span><b><?= h(cur($paid, $cur)) ?></b></div><div class="grand"><span>Balance</span><b><?= h(cur(max(0, (float) $d['total'] - $paid), $cur)) ?></b></div><?php endif; ?>
    <div class="private"><span>Net cost · profit (private)</span><b><?= h(cur($d['cost'], $cur)) ?> · <?= h(cur($profit, $cur)) ?><?= (float) $d['total'] > 0 ? ' (' . round($profit / max(1, (float) $d['total'] - (float) $d['vat']) * 100) . '%)' : '' ?></b></div>
  </div>
</section>

<div class="cols">
<section class="card">
  <h2 class="card-title">Document settings</h2>
  <div class="grid2">
    <label>Currency<select name="currency"><option <?= $cur === 'USD' ? 'selected' : '' ?>>USD</option><option <?= $cur === 'KES' ? 'selected' : '' ?>>KES</option></select></label>
    <label>Markup on price-list items (%)<input name="markup" inputmode="decimal" value="<?= h((string) (float) $d['markup']) ?>"></label>
    <label>Date<input type="date" name="issue_date" value="<?= h((string) $d['issue_date']) ?>"></label>
    <label><?= $isQuote ? 'Valid until' : 'Due date' ?><input type="date" name="due_date" value="<?= h((string) $d['due_date']) ?>"></label>
    <label>Discount (amount)<input name="discount" inputmode="decimal" value="<?= h((string) (float) $d['discount']) ?>"></label>
    <label>VAT<select name="vat_mode"><option value="none" <?= $d['vat_mode'] === 'none' ? 'selected' : '' ?>>Not charged</option><option value="exclusive" <?= $d['vat_mode'] === 'exclusive' ? 'selected' : '' ?>>Add on top</option><option value="inclusive" <?= $d['vat_mode'] === 'inclusive' ? 'selected' : '' ?>>Included in prices</option></select></label>
    <label>VAT rate (%)<input name="vat_rate" inputmode="decimal" value="<?= h((string) (float) $d['vat_rate']) ?>"></label>
    <?php if (!$isQuote): ?><label>Deposit to confirm (%)<input name="deposit_pct" inputmode="decimal" value="<?= h((string) (float) $d['deposit_pct']) ?>"></label>
    <label>KRA eTIMS invoice no. <span class="opt">(if issued)</span><input name="etims_no" value="<?= h((string) $d['etims_no']) ?>" maxlength="60"></label><?php endif; ?>
  </div>
  <p class="hint">Changing the currency converts every line at 1 USD = <?= h((string) usd_rate()) ?> KES. A new markup applies to items added next — or use “Re-apply markup”.</p>
  <label>Note to the client <span class="opt">(shown on the document)</span><textarea name="notes" rows="3" placeholder="e.g. Itinerary: Day 1 Nairobi → Mara…"><?= h((string) $d['notes']) ?></textarea></label>
  <label>Terms<textarea name="terms" rows="3"><?= h((string) $d['terms']) ?></textarea></label>
</section>
<section class="card">
  <h2 class="card-title">Status</h2>
  <div class="statusbtns"><?php foreach (DOC_STATUS[$d['type']] as $k => $l): if (!$isQuote && in_array($k, ['partial', 'paid'], true)) continue; ?><button type="submit" form="st_<?= $k ?>" class="btn <?= $d['status'] === $k ? '' : 'ghost' ?> sm"><?= h($l) ?></button><?php endforeach; ?></div>
  <?php if (!$isQuote): ?><p class="hint">Part-paid and Paid are set automatically when you record payments on the booking page.</p><?php endif; ?>
  <?php if ($d['sent_at']): ?><p class="muted small">Last sent <?= h(fdate($d['sent_at'], 'j M Y, H:i')) ?>.</p><?php endif; ?>
  <?php if ($d['accepted_at']): ?><p class="muted small">Accepted <?= h(fdate($d['accepted_at'], 'j M Y, H:i')) ?>.</p><?php endif; ?>
  <h2 class="card-title" style="margin-top:14px">More</h2>
  <div class="statusbtns">
    <button type="submit" form="remk" class="btn ghost sm">Re-apply markup</button>
    <?php if ($isQuote): ?><button type="submit" form="dup" class="btn ghost sm">Duplicate as new quote</button><?php endif; ?>
    <?php if (can_delete() && ($d['status'] === 'draft' || ($isQuote && $d['status'] !== 'accepted'))): ?><button type="submit" form="del" class="btn ghost sm danger-text">Delete</button><?php endif; ?>
  </div>
</section>
</div>
<div class="actions sticky-save"><button class="btn" name="then" value=""><?= icon('check', 18) ?> Save <?= mb_strtolower($label) ?></button><button class="btn ghost" name="then" value="print" formtarget="_blank"><?= icon('eye', 18) ?> Save &amp; preview</button></div>
</form>

<?php foreach (DOC_STATUS[$d['type']] as $k => $l): ?><form method="post" id="st_<?= $k ?>" hidden><?= csrf_field() ?><input type="hidden" name="do" value="status"><input type="hidden" name="status" value="<?= $k ?>"></form><?php endforeach; ?>
<form method="post" id="remk" hidden data-confirm="Re-price all price-list items at the current markup? Manual price edits on those lines will be replaced."><?= csrf_field() ?><input type="hidden" name="do" value="remarkup"></form>
<form method="post" id="dup" hidden><?= csrf_field() ?><input type="hidden" name="do" value="duplicate"></form>
<form method="post" id="del" hidden data-confirm="Delete this <?= mb_strtolower($label) ?>?"><?= csrf_field() ?><input type="hidden" name="do" value="delete"></form>

<section class="card">
  <h2 class="card-title">Add from your price list</h2>
  <p class="muted small">Prices are worked out for <?= h(RESIDENCY[$res]) ?> guests in <?= h($cur) ?>, with your <?= (float) $d['markup'] ?>% markup added. Save any edits above first.</p>
  <div class="adders">
    <form method="post" class="form adder"><?= csrf_field() ?><input type="hidden" name="do" value="add_hotel">
      <h3><?= icon('bed', 18) ?> Hotel / camp</h3>
      <?php if (!$hotels): ?><p class="muted small">No hotels yet. <a href="<?= url('admin/hotels.php?new=1') ?>">Add one</a>.</p><?php else: ?>
      <label>Hotel<select name="h_id" required><?php foreach ($hotels as $hh): ?><option value="<?= (int) $hh['id'] ?>"><?= h(($hh['dest'] ? $hh['dest'] . ' — ' : '') . $hh['name']) ?></option><?php endforeach; ?></select></label>
      <div class="grid2"><label>Check-in<input type="date" name="h_in" value="<?= h((string) $b['start_date']) ?>" required></label><label>Nights<input type="number" name="h_nights" min="1" max="60" value="<?= $nights ?>"></label>
      <label>Adults sharing<input type="number" name="h_sharing" min="0" max="99" value="<?= $sharing ?>"></label><label>Adults in single rooms<input type="number" name="h_single" min="0" max="99" value="<?= $singles ?>"></label>
      <label>Children<input type="number" name="h_children" min="0" max="99" value="<?= (int) $b['children'] ?>"></label></div>
      <button class="btn sm"><?= icon('plus', 16) ?> Add stay</button><?php endif; ?>
    </form>
    <form method="post" class="form adder"><?= csrf_field() ?><input type="hidden" name="do" value="add_transport">
      <h3><?= icon('car', 18) ?> Transport</h3>
      <?php if (!$transport): ?><p class="muted small">No transport yet. <a href="<?= url('admin/content.php?type=transport&add=1') ?>">Add one</a>.</p><?php else: ?>
      <label>Option<select name="t_id" required><?php foreach ($transport as $tt): ?><option value="<?= (int) $tt['id'] ?>"><?= h($tt['name'] . ' — ' . (TRANSPORT_UNITS[$tt['unit']] ?? '')) ?></option><?php endforeach; ?></select></label>
      <div class="grid2"><label>Quantity <span class="opt">(days / trips / seats)</span><input name="t_qty" inputmode="decimal" value="<?= $tripDays ?>"></label><label>Date<input type="date" name="t_from" value="<?= h((string) $b['start_date']) ?>"></label></div>
      <button class="btn sm"><?= icon('plus', 16) ?> Add transport</button><?php endif; ?>
    </form>
    <form method="post" class="form adder"><?= csrf_field() ?><input type="hidden" name="do" value="add_extra">
      <h3><?= icon('ticket', 18) ?> Park fee / activity</h3>
      <?php if (!$extras): ?><p class="muted small">No park fees yet. <a href="<?= url('admin/content.php?type=extras&add=1') ?>">Add one</a>.</p><?php else: ?>
      <label>Item<select name="x_id" required><?php foreach ($extras as $xx): ?><option value="<?= (int) $xx['id'] ?>"><?= h(($xx['dest'] ? $xx['dest'] . ' — ' : '') . $xx['name'] . ' (' . (EXTRA_UNITS[$xx['unit']] ?? '') . ')') ?></option><?php endforeach; ?></select></label>
      <div class="grid2"><label>Adults<input type="number" name="x_adults" min="0" max="99" value="<?= (int) $b['adults'] ?>"></label><label>Children<input type="number" name="x_children" min="0" max="99" value="<?= (int) $b['children'] ?>"></label>
      <label>Days <span class="opt">(if per day)</span><input name="x_days" inputmode="decimal" value="<?= $nights ?>"></label><label>Date<input type="date" name="x_from" value="<?= h((string) $b['start_date']) ?>"></label></div>
      <button class="btn sm"><?= icon('plus', 16) ?> Add fee</button><?php endif; ?>
    </form>
    <form method="post" class="form adder"><?= csrf_field() ?><input type="hidden" name="do" value="add_custom">
      <h3><?= icon('plus', 18) ?> Other item</h3>
      <label>Description<input name="c_desc" required maxlength="255" placeholder="e.g. Bush dinner, Guide tips"></label>
      <label>Details <span class="opt">(optional)</span><input name="c_detail" maxlength="1000"></label>
      <div class="grid2"><label>Qty<input name="c_qty" inputmode="decimal" value="1"></label><label>Unit price (<?= h($cur) ?>)<input name="c_price" inputmode="decimal" required></label>
      <label>Your net cost total <span class="opt">(private)</span><input name="c_cost" inputmode="decimal" value="0"></label></div>
      <button class="btn sm"><?= icon('plus', 16) ?> Add item</button>
    </form>
  </div>
</section>
<?php admin_footer();
