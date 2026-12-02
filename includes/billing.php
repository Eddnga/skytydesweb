<?php
declare(strict_types=1);

/**
 * Bookings & billing: price list lookups, quotation / invoice maths,
 * document numbers and the private links clients use to view documents.
 *
 * Money rule: the price list holds NET (supplier) prices. When a line is added
 * to a quote, the quote's markup % is added on top and both are stored, so the
 * dashboard can show the profit while the client only ever sees the selling price.
 */

const RESIDENCY = ['resident' => 'Resident / citizen (East Africa)', 'non_resident' => 'Non-resident'];
const BOOKING_STATUS = ['enquiry' => 'Enquiry', 'quoted' => 'Quoted', 'confirmed' => 'Confirmed', 'paid' => 'Paid in full', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
const DOC_STATUS = [
    'quote' => ['draft' => 'Draft', 'sent' => 'Sent', 'accepted' => 'Accepted', 'declined' => 'Declined', 'expired' => 'Expired'],
    'invoice' => ['draft' => 'Draft', 'issued' => 'Issued', 'partial' => 'Part-paid', 'paid' => 'Paid', 'cancelled' => 'Cancelled'],
];
const PAY_METHODS = ['mpesa' => 'M-Pesa', 'bank' => 'Bank transfer', 'card' => 'Card', 'cash' => 'Cash', 'other' => 'Other'];
const TRANSPORT_UNITS = ['day' => 'per vehicle per day', 'trip' => 'per trip / transfer', 'seat' => 'per person (seat)'];
const EXTRA_UNITS = ['person_day' => 'per person per day', 'person' => 'per person', 'group' => 'per group'];

function bsetting(string $k, string $default = ''): string
{
    $v = setting('bill_' . $k);
    return $v !== '' ? $v : $default;
}
function usd_rate(): float
{
    return max(1.0, (float) bsetting('usd_kes', '130'));
}
/** Converts between KES and USD using the rate in Billing settings. */
function fx(float $amount, string $from, string $to): float
{
    if ($from === $to) return $amount;
    if ($from === 'USD' && $to === 'KES') return $amount * usd_rate();
    if ($from === 'KES' && $to === 'USD') return $amount / usd_rate();
    return $amount;
}
function cur(float|string|null $amount, string $currency): string
{
    return $currency . ' ' . number_format((float) $amount, 2);
}

// ---------- numbering: Q-2026-0001, INV-2026-0001, V-2026-0001, SKY-2026-001, R-2026-0001 ----------
function next_number(string $kind): string
{
    $prefix = ['quote' => bsetting('prefix_quote', 'Q'), 'invoice' => bsetting('prefix_invoice', 'INV'), 'voucher' => bsetting('prefix_voucher', 'V'), 'booking' => 'SKY', 'receipt' => 'R'][$kind];
    $year = date('Y');
    $key = 'bill_seq_' . $kind . '_' . $year;
    $n = (int) setting($key) + 1;
    // never collide, even if numbers were edited or rows imported
    $table = ['quote' => 'billing_docs', 'invoice' => 'billing_docs', 'voucher' => 'vouchers', 'booking' => 'bookings', 'receipt' => 'payments'][$kind];
    $col = ['booking' => 'ref', 'receipt' => 'receipt_no'][$kind] ?? 'number';
    do {
        $num = $prefix . '-' . $year . '-' . str_pad((string) $n, $kind === 'booking' ? 3 : 4, '0', STR_PAD_LEFT);
        $taken = (int) val("SELECT COUNT(*) FROM $table WHERE $col = ?", [$num]);
        if ($taken) $n++;
    } while ($taken);
    set_setting($key, (string) $n);
    return $num;
}

// ---------- price list ----------
/** The rate row that applies to a hotel on a given night (latest-starting season wins on overlaps). */
function hotel_rate_for(int $hotelId, string $date): ?array
{
    return row('SELECT * FROM hotel_rates WHERE hotel_id = ? AND date_from <= ? AND date_to >= ? ORDER BY date_from DESC, id DESC LIMIT 1', [$hotelId, $date, $date]) ?: null;
}

/**
 * Prices a hotel stay night by night (so a stay that crosses seasons is right).
 * Returns ['ok'=>bool, 'error'=>?, 'net'=>total in $currency, 'nights'=>n, 'detail'=>text, 'meal'=>plan]
 */
function price_hotel(int $hotelId, string $checkIn, int $nights, int $sharing, int $singles, int $children, string $residency, string $currency): array
{
    $hotel = row('SELECT * FROM hotels WHERE id = ?', [$hotelId]);
    if (!$hotel) return ['ok' => false, 'error' => 'Hotel not found.'];
    if ($nights < 1) return ['ok' => false, 'error' => 'Enter at least one night.'];
    $p = $residency === 'resident' ? 'res' : 'nr';
    $total = 0.0; $seasons = []; $meal = '';
    for ($i = 0; $i < $nights; $i++) {
        $d = date('Y-m-d', strtotime($checkIn . " +$i day"));
        $r = hotel_rate_for($hotelId, $d);
        if (!$r) return ['ok' => false, 'error' => "No rate for {$hotel['name']} on " . fdate($d) . '. Add a season covering that date in the price list.'];
        $pps = (float) $r[$p . '_pps'];
        $night = $sharing * $pps + $singles * ($pps + (float) $r[$p . '_single']) + $children * (float) $r[$p . '_child'];
        $total += fx($night, $r['currency'], $currency);
        $seasons[$r['label']] = true;
        $meal = $r['meal_plan'] ?: ($hotel['meal_plan'] ?: '');
    }
    $who = array_filter([$sharing ? "$sharing adult" . ($sharing > 1 ? 's' : '') . ' sharing' : '', $singles ? "$singles single" : '', $children ? "$children child" . ($children > 1 ? 'ren' : '') : '']);
    $out = date('j M', strtotime($checkIn . " +$nights day"));
    return ['ok' => true, 'net' => round($total, 2), 'nights' => $nights, 'meal' => $meal, 'hotel' => $hotel,
        'detail' => $nights . ' night' . ($nights > 1 ? 's' : '') . ' · ' . date('j M', strtotime($checkIn)) . ' – ' . $out . ' · ' . implode(', ', $who) . ($meal ? ' · ' . $meal : '') . ' · ' . implode('/', array_keys($seasons)) . ' season'];
}

function price_transport(int $id, float $qty, string $currency): array
{
    $t = row('SELECT * FROM transport WHERE id = ?', [$id]);
    if (!$t) return ['ok' => false, 'error' => 'Transport option not found.'];
    $unit = fx((float) $t['rate'], $t['currency'], $currency);
    return ['ok' => true, 'unit' => round($unit, 2), 'item' => $t, 'detail' => rtrim(rtrim(number_format($qty, 2), '0'), '.') . ' × ' . (TRANSPORT_UNITS[$t['unit']] ?? $t['unit'])];
}

function price_extra(int $id, int $adults, int $children, float $days, string $residency, string $currency): array
{
    $x = row('SELECT * FROM extras WHERE id = ?', [$id]);
    if (!$x) return ['ok' => false, 'error' => 'Item not found.'];
    $p = $residency === 'resident' ? 'res' : 'nr';
    if ($x['unit'] === 'group') { $each = (float) $x[$p . '_adult']; $mult = 1; }
    else { $each = $adults * (float) $x[$p . '_adult'] + $children * (float) $x[$p . '_child']; $mult = $x['unit'] === 'person_day' ? max(1, $days) : 1; }
    $unit = fx($each, $x['currency'], $currency);
    $detail = ($x['unit'] === 'group' ? 'Per group' : $adults . ' adult' . ($adults > 1 ? 's' : '') . ($children ? ", $children child" . ($children > 1 ? 'ren' : '') : '')) . ($x['unit'] === 'person_day' ? ' · ' . $mult . ' day' . ($mult > 1 ? 's' : '') : '') . ' · ' . RESIDENCY[$residency];
    return ['ok' => true, 'unit' => round($unit, 2), 'qty' => $mult, 'item' => $x, 'detail' => $detail];
}

// ---------- documents ----------
function doc_lines(int $docId): array
{
    return rows('SELECT * FROM billing_lines WHERE doc_id = ? ORDER BY sort, id', [$docId]);
}

/** Recalculates and stores subtotal, VAT, total and cost for a quote or invoice. */
function recalc_doc(int $docId): array
{
    $d = row('SELECT * FROM billing_docs WHERE id = ?', [$docId]);
    $sub = 0.0; $cost = 0.0;
    foreach (doc_lines($docId) as $l) {
        $lt = round((float) $l['qty'] * (float) $l['unit_price'], 2);
        if (abs($lt - (float) $l['total']) > 0.001) q('UPDATE billing_lines SET total = ? WHERE id = ?', [$lt, $l['id']]);
        $sub += $lt; $cost += (float) $l['cost'];
    }
    $after = max(0, $sub - (float) $d['discount']);
    $rate = (float) $d['vat_rate'] / 100;
    if ($d['vat_mode'] === 'exclusive') { $vat = round($after * $rate, 2); $total = $after + $vat; }
    elseif ($d['vat_mode'] === 'inclusive') { $vat = round($after - $after / (1 + $rate), 2); $total = $after; }
    else { $vat = 0; $total = $after; }
    q('UPDATE billing_docs SET subtotal = ?, vat = ?, total = ?, cost = ?, updated_at = ? WHERE id = ?', [round($sub, 2), $vat, round($total, 2), round($cost, 2), now(), $docId]);
    return ['subtotal' => $sub, 'vat' => $vat, 'total' => $total, 'cost' => $cost];
}

function paid_total(int $invoiceId): float
{
    $sum = 0.0;
    $d = row('SELECT currency FROM billing_docs WHERE id = ?', [$invoiceId]);
    foreach (rows('SELECT amount, currency FROM payments WHERE doc_id = ?', [$invoiceId]) as $p) $sum += fx((float) $p['amount'], $p['currency'], $d['currency'] ?? 'KES');
    return round($sum, 2);
}
/** Sets an invoice to Issued / Part-paid / Paid from its payments, and the booking to Paid when settled. */
function refresh_invoice_status(int $invoiceId): void
{
    $d = row('SELECT * FROM billing_docs WHERE id = ?', [$invoiceId]);
    if (!$d || $d['status'] === 'cancelled') return;
    $paid = paid_total($invoiceId);
    if ($d['status'] === 'draft' && $paid <= 0) return; // a payment on a draft issues it
    $st = $paid >= (float) $d['total'] - 0.5 && (float) $d['total'] > 0 ? 'paid' : ($paid > 0 ? 'partial' : 'issued');
    q('UPDATE billing_docs SET status = ? WHERE id = ?', [$st, $invoiceId]);
    if ($st === 'paid') q("UPDATE bookings SET status = 'paid' WHERE id = ? AND status IN ('quoted','confirmed','enquiry')", [$d['booking_id']]);
    elseif ($paid > 0) q("UPDATE bookings SET status = 'confirmed' WHERE id = ? AND status IN ('quoted','enquiry')", [$d['booking_id']]);
}

/** Copies a document (quote → invoice) including its lines. */
function copy_doc(int $fromId, string $toType): int
{
    $s = row('SELECT * FROM billing_docs WHERE id = ?', [$fromId]);
    $days = (int) bsetting('due_days', '14');
    $id = insert('billing_docs', [
        'type' => $toType, 'number' => next_number($toType), 'booking_id' => $s['booking_id'], 'source_id' => $s['id'], 'currency' => $s['currency'],
        'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', time() + $days * 86400), 'status' => $toType === 'invoice' ? 'issued' : 'draft',
        'markup' => $s['markup'], 'discount' => $s['discount'], 'vat_mode' => $s['vat_mode'], 'vat_rate' => $s['vat_rate'],
        'deposit_pct' => $toType === 'invoice' ? (float) bsetting('deposit_pct', '30') : null,
        'notes' => $s['notes'], 'terms' => $toType === 'invoice' ? bsetting('invoice_terms', default_terms('invoice')) : $s['terms'],
        'created_by' => $_SESSION['uid'] ?? null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach (doc_lines($fromId) as $l) {
        unset($l['id']);
        $l['doc_id'] = $id;
        insert('billing_lines', $l);
    }
    recalc_doc($id);
    return $id;
}

function default_terms(string $type): string
{
    return $type === 'invoice'
        ? "A deposit secures your booking; the balance is due before travel. Payments are non-refundable once accommodation is confirmed, except where the supplier refunds us. Prices include the services listed only."
        : "Prices are subject to availability at the time of booking and may change if park fees, taxes or supplier rates change. This quotation is valid until the date shown.";
}

// ---------- private links for clients ----------
function doc_token(string $type, int $id): string
{
    return substr(hash_hmac('sha256', "doc|$type|$id", secret_key()), 0, 24);
}
function doc_link(string $type, int $id): string
{
    return abs_url('view.php?d=' . $type . '-' . $id . '-' . doc_token($type, $id));
}
/** Parses "quote-12-<token>" and checks the token. Returns [type, id] or null. */
function parse_doc_link(string $d): ?array
{
    if (!preg_match('/^(quote|invoice|voucher|receipt)-(\d{1,9})-([a-f0-9]{24})$/', $d, $m)) return null;
    return hash_equals(doc_token($m[1], (int) $m[2]), $m[3]) ? [$m[1], (int) $m[2]] : null;
}

function wa_share_link(?string $phone, string $text): string
{
    $digits = preg_replace('/\D+/', '', (string) $phone);
    if (str_starts_with($digits, '0')) $digits = '254' . substr($digits, 1);
    return 'https://wa.me/' . $digits . '?text=' . rawurlencode($text);
}
