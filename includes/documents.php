<?php
declare(strict_types=1);

/**
 * Printable A4 documents: quotation, invoice, payment receipt and booking voucher.
 * Used by the dashboard preview (admin/print.php) and the client's private link (view.php).
 * "Save as PDF" is the browser's print dialog, so the PDF matches the page exactly.
 */

/** Loads everything a document needs, or null if it doesn't exist. */
function load_document(string $type, int $id): ?array
{
    if ($type === 'receipt') {
        $p = row('SELECT * FROM payments WHERE id = ?', [$id]);
        if (!$p) return null;
        $doc = row('SELECT * FROM billing_docs WHERE id = ?', [$p['doc_id']]);
        $b = row('SELECT * FROM bookings WHERE id = ?', [$doc['booking_id']]);
        return ['type' => $type, 'pay' => $p, 'doc' => $doc, 'b' => $b, 'client' => $b['client_id'] ? row('SELECT * FROM clients WHERE id = ?', [$b['client_id']]) : null];
    }
    if ($type === 'voucher') {
        $v = row('SELECT * FROM vouchers WHERE id = ?', [$id]);
        if (!$v) return null;
        $b = row('SELECT * FROM bookings WHERE id = ?', [$v['booking_id']]);
        return ['type' => $type, 'v' => $v, 'b' => $b, 'client' => $b['client_id'] ? row('SELECT * FROM clients WHERE id = ?', [$b['client_id']]) : null];
    }
    $doc = row('SELECT * FROM billing_docs WHERE id = ? AND type = ?', [$id, $type]);
    if (!$doc) return null;
    $b = row('SELECT * FROM bookings WHERE id = ?', [$doc['booking_id']]);
    return ['type' => $type, 'doc' => $doc, 'lines' => doc_lines($id), 'b' => $b, 'client' => $b['client_id'] ? row('SELECT * FROM clients WHERE id = ?', [$b['client_id']]) : null,
        'paid' => $type === 'invoice' ? paid_total($id) : 0];
}

/** Renders the document page. $toolbar is HTML shown above the paper (never printed). */
function render_document(array $D, string $toolbar = ''): void
{
    $type = $D['type'];
    $b = $D['b']; $c = $D['client'];
    $co = bsetting('company', 'SkyTydes Safaris');
    $title = ['quote' => 'Quotation', 'invoice' => ($D['doc']['vat_mode'] ?? 'none') !== 'none' ? 'Tax invoice' : 'Invoice', 'receipt' => 'Payment receipt', 'voucher' => ($D['v']['kind'] ?? '') === 'client' ? 'Booking confirmation & voucher' : 'Service voucher'][$type];
    $number = $type === 'receipt' ? $D['pay']['receipt_no'] : ($type === 'voucher' ? $D['v']['number'] : $D['doc']['number']);
    $guests = trim((string) $b['guests']) ?: ($c['name'] ?? '');
    $pax = (int) $b['adults'] . ' adult' . ($b['adults'] > 1 ? 's' : '') . ($b['children'] ? ', ' . (int) $b['children'] . ' child' . ($b['children'] > 1 ? 'ren' : '') : '');
    $dates = $b['start_date'] ? fdate($b['start_date']) . ($b['end_date'] && $b['end_date'] !== $b['start_date'] ? ' – ' . fdate($b['end_date']) : '') : 'To be confirmed';
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title><?= h($title . ' ' . $number . ' · ' . $co) ?></title>
<link rel="icon" href="<?= asset('img/favicon-32.png') ?>">
<link rel="stylesheet" href="<?= asset('css/document.css') ?>">
</head><body>
<?= $toolbar ?>
<main class="paper">
  <header class="dhead">
    <img src="<?= asset('img/logo-color.svg') ?>" alt="<?= h($co) ?>" class="dlogo">
    <div class="dco"><b><?= h($co) ?></b><br><?= nl2br(h(bsetting('address', "Mobil Plaza, Muthaiga\nNairobi, Kenya"))) ?><br><?= h(bsetting('phones', '')) ?><br><?= h(bsetting('email', 'info@skytydessafaris.com')) ?><?= bsetting('kra_pin') ? '<br>KRA PIN: ' . h(bsetting('kra_pin')) : '' ?></div>
  </header>
  <div class="dtitle"><h1><?= h($title) ?></h1>
    <table class="dmeta"><tr><th>Number</th><td><?= h($number) ?></td></tr>
    <?php if ($type === 'quote' || $type === 'invoice'): ?><tr><th>Date</th><td><?= h(fdate($D['doc']['issue_date'])) ?></td></tr>
      <?php if ($D['doc']['due_date']): ?><tr><th><?= $type === 'quote' ? 'Valid until' : 'Due date' ?></th><td><?= h(fdate($D['doc']['due_date'])) ?></td></tr><?php endif; ?>
      <?php if ($type === 'invoice' && $D['doc']['etims_no']): ?><tr><th>eTIMS no.</th><td><?= h($D['doc']['etims_no']) ?></td></tr><?php endif; ?>
    <?php elseif ($type === 'receipt'): ?><tr><th>Date</th><td><?= h(fdate($D['pay']['paid_on'])) ?></td></tr><tr><th>Invoice</th><td><?= h($D['doc']['number']) ?></td></tr>
    <?php else: ?><tr><th>Issued</th><td><?= h(fdate($D['v']['created_at'])) ?></td></tr><?php endif; ?>
    <tr><th>Booking</th><td><?= h($b['ref']) ?></td></tr></table>
  </div>

  <?php if ($type === 'voucher' && $D['v']['status'] === 'cancelled'): ?><p class="void">CANCELLED — this voucher is no longer valid</p><?php endif; ?>

  <section class="parties">
    <?php if ($type === 'voucher' && $D['v']['kind'] === 'supplier'): ?>
      <div><h3>To (supplier)</h3><b><?= h((string) $D['v']['supplier_name']) ?></b><?= $D['v']['supplier_contact'] ? '<br>' . h($D['v']['supplier_contact']) : '' ?></div>
      <div><h3>Guests</h3><b><?= nl2br(h($guests)) ?></b><br><?= h($pax) ?></div>
    <?php else: ?>
      <div><h3><?= $type === 'voucher' ? 'Guest' : ($type === 'receipt' ? 'Received from' : 'Prepared for') ?></h3><b><?= h($c['name'] ?? '') ?></b>
        <?php if ($c): ?><?= $c['company'] ? '<br>' . h($c['company']) : '' ?><?= $c['address'] ? '<br>' . nl2br(h($c['address'])) : '' ?><?= $c['phone'] ? '<br>' . h($c['phone']) : '' ?><?= $c['email'] ? '<br>' . h($c['email']) : '' ?><?= $c['kra_pin'] && $type === 'invoice' ? '<br>KRA PIN: ' . h($c['kra_pin']) : '' ?><?php endif; ?></div>
      <div><h3>Trip</h3><b><?= h($b['title']) ?></b><br><?= h($dates) ?><br><?= h($pax) ?></div>
    <?php endif; ?>
  </section>

  <?php if ($type === 'quote' || $type === 'invoice'): $d = $D['doc']; $cur = $d['currency']; ?>
    <table class="items"><thead><tr><th>Description</th><th class="r">Qty</th><th class="r">Unit price</th><th class="r">Amount (<?= h($cur) ?>)</th></tr></thead><tbody>
    <?php foreach ($D['lines'] as $l): ?><tr><td><b><?= h($l['description']) ?></b><?= $l['detail'] ? '<br><span class="det">' . h($l['detail']) . '</span>' : '' ?></td>
      <td class="r"><?= h(rtrim(rtrim(number_format((float) $l['qty'], 2), '0'), '.')) ?></td><td class="r"><?= h(number_format((float) $l['unit_price'], 2)) ?></td><td class="r"><?= h(number_format((float) $l['total'], 2)) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <table class="tot">
      <tr><th>Subtotal</th><td><?= h(cur($d['subtotal'], $cur)) ?></td></tr>
      <?php if ((float) $d['discount']): ?><tr><th>Discount</th><td>− <?= h(cur($d['discount'], $cur)) ?></td></tr><?php endif; ?>
      <?php if ($d['vat_mode'] !== 'none'): ?><tr><th>VAT <?= (float) $d['vat_rate'] ?>%<?= $d['vat_mode'] === 'inclusive' ? ' (included)' : '' ?></th><td><?= h(cur($d['vat'], $cur)) ?></td></tr><?php endif; ?>
      <tr class="g"><th>Total</th><td><?= h(cur($d['total'], $cur)) ?></td></tr>
      <?php if ($type === 'invoice'): $bal = max(0, (float) $d['total'] - $D['paid']); $dep = (float) $d['deposit_pct'] > 0 ? (float) $d['total'] * (float) $d['deposit_pct'] / 100 : 0; ?>
        <?php if ($D['paid'] > 0): ?><tr><th>Paid</th><td><?= h(cur($D['paid'], $cur)) ?></td></tr><?php endif; ?>
        <tr class="g"><th>Balance due</th><td><?= h(cur($bal, $cur)) ?></td></tr>
        <?php if ($dep && $D['paid'] < $dep - 0.5): ?><tr><th>Deposit to confirm (<?= (float) $d['deposit_pct'] ?>%)</th><td><?= h(cur($dep - $D['paid'], $cur)) ?></td></tr><?php endif; ?>
      <?php endif; ?>
    </table>
    <?php if ($d['notes']): ?><section class="block"><h3>Notes</h3><div class="pre"><?= h($d['notes']) ?></div></section><?php endif; ?>
    <?php if ($type === 'invoice'): ?><section class="pay"><div><h3>Pay by M-Pesa</h3><div class="pre"><?= h(str_replace('your invoice number', $d['number'], bsetting('mpesa', "Paybill: [NUMBER]\nAccount: your invoice number"))) ?></div></div>
      <div><h3>Pay by bank transfer</h3><div class="pre"><?= h(bsetting('bank', '')) ?></div><p class="det">Please use <b><?= h($d['number']) ?></b> as the payment reference.</p></div></section><?php endif; ?>
    <?php if ($d['terms']): ?><section class="block terms"><h3>Terms</h3><div class="pre"><?= h($d['terms']) ?></div></section><?php endif; ?>

  <?php elseif ($type === 'receipt'): $p = $D['pay']; $d = $D['doc']; $bal = max(0, (float) $d['total'] - paid_total((int) $d['id'])); ?>
    <table class="items"><tbody>
      <tr><td>Amount received</td><td class="r"><b class="big"><?= h(cur($p['amount'], $p['currency'])) ?></b></td></tr>
      <tr><td>Payment method</td><td class="r"><?= h(PAY_METHODS[$p['method']] ?? $p['method']) ?><?= $p['reference'] ? ' · ' . h($p['reference']) : '' ?></td></tr>
      <tr><td>For invoice</td><td class="r"><?= h($d['number']) ?> (total <?= h(cur($d['total'], $d['currency'])) ?>)</td></tr>
      <?php if ($p['note']): ?><tr><td>Note</td><td class="r"><?= h($p['note']) ?></td></tr><?php endif; ?>
      <tr><td>Balance remaining</td><td class="r"><b><?= h(cur($bal, $d['currency'])) ?></b></td></tr>
    </tbody></table>
    <p class="thanks">Thank you for your payment.</p>

  <?php else: $v = $D['v']; ?>
    <table class="items"><tbody>
      <tr><td>Dates</td><td><?= h(fdate($v['date_from']) . ($v['date_to'] && $v['date_to'] !== $v['date_from'] ? ' – ' . fdate($v['date_to']) : '')) ?></td></tr>
      <?php if ($v['kind'] === 'client'): ?><tr><td>Guests</td><td><?= nl2br(h($guests)) ?><br><span class="det"><?= h($pax) ?></span></td></tr><?php endif; ?>
      <tr><td>Services</td><td><div class="pre"><?= h((string) $v['services']) ?></div></td></tr>
      <?php if ($v['notes']): ?><tr><td>Notes</td><td><div class="pre"><?= h($v['notes']) ?></div></td></tr><?php endif; ?>
    </tbody></table>
    <section class="block terms"><div class="pre"><?= h(bsetting('voucher_note', 'Please present this voucher on arrival.')) ?></div></section>
    <section class="sign"><div><span></span>Authorised for <?= h($co) ?></div><div><span></span><?= $v['kind'] === 'supplier' ? 'Received by supplier' : 'Emergency contact: ' . h(bsetting('phones', '')) ?></div></section>
  <?php endif; ?>

  <footer class="dfoot"><?= h($co) ?> · <?= h(str_replace("\n", ' · ', bsetting('address', 'Nairobi, Kenya'))) ?> · skytydessafaris.com</footer>
</main>
<script src="<?= asset('js/document.js') ?>" defer></script>
</body></html><?php
}
