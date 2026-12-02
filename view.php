<?php
declare(strict_types=1);
/**
 * A client's private link to a quotation, invoice, receipt or voucher (no login).
 * The link carries a signature, so it can't be guessed or changed to see someone else's document.
 */
require __DIR__ . '/includes/bootstrap.php';
require_once ROOT . '/includes/documents.php';
$ref = parse_doc_link((string) input('d'));
if (!$ref || !throttle('docview:' . client_ip(), 120, 3600)) not_found();
[$type, $id] = $ref;
$D = load_document($type, $id);
if (!$D) not_found();
$msg = '';

// the client accepts a quotation
if ($type === 'quote' && is_post() && input('do') === 'accept') {
    csrf_check();
    $d = $D['doc'];
    if (in_array($d['status'], ['draft', 'sent'], true) && (!$d['due_date'] || $d['due_date'] >= date('Y-m-d'))) {
        $by = mb_substr(trim(input('by')), 0, 120);
        q("UPDATE billing_docs SET status = 'accepted', accepted_at = ?, notes = ? WHERE id = ?", [now(), trim(($d['notes'] ? $d['notes'] . "\n\n" : '') . 'Accepted online by ' . ($by ?: 'the client') . ' on ' . date('j M Y, H:i')), $id]);
        q("UPDATE bookings SET status = 'confirmed' WHERE id = ? AND status IN ('enquiry','quoted')", [$d['booking_id']]);
        audit('visitor_quote_accepted', 'billing_docs', $id, ['name' => $d['number'] . ' (' . $D['b']['ref'] . ')', 'by' => $by]);
        // tell the team
        $to = setting('mail_reply_to') ?: (setting('mail_from_email') ?: setting('email'));
        if (mail_ready() && filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $num = $d['number']; $who = $by ?: ($D['client']['name'] ?? 'The client'); $bk = $D['b']['ref'];
            after_response(function () use ($to, $num, $who, $bk) {
                $html = '<p><b>' . h($who) . '</b> accepted quotation <b>' . h($num) . '</b> (booking ' . h($bk) . ').</p><p>Open the dashboard → Bookings to convert it to an invoice.</p>';
                send_mail($to, "Quote $num accepted by $who", $html, '', 'notify', null, false);
            });
        }
        redirect('view.php?d=' . rawurlencode((string) input('d')) . '&ok=1');
    }
    $msg = 'This quotation can no longer be accepted online — please message us on WhatsApp.';
}

$co = bsetting('company', 'SkyTydes Safaris');
$wa = setting('whatsapp') ? 'https://wa.me/' . preg_replace('/\D+/', '', setting('whatsapp')) . '?text=' . rawurlencode('Hi SkyTydes! About ' . ($type === 'receipt' ? $D['pay']['receipt_no'] : ($type === 'voucher' ? $D['v']['number'] : $D['doc']['number'])) . '…') : '';
$bar = '<div class="bar"><div><b>' . h($co) . '</b></div><div class="acts">';
if ($type === 'quote') {
    $d = $D['doc'];
    if (input('ok') === '1' || $d['status'] === 'accepted') $bar .= '<span class="ok">✓ Accepted — thank you! We\'ll send your invoice shortly.</span>';
    elseif (in_array($d['status'], ['draft', 'sent'], true) && (!$d['due_date'] || $d['due_date'] >= date('Y-m-d'))) {
        $bar .= '<form method="post" data-accept>' . csrf_field() . '<input type="hidden" name="do" value="accept"><input name="by" maxlength="120" placeholder="Your name" aria-label="Your name" value="' . h($D['client']['name'] ?? '') . '"><button>Accept this quotation</button></form>';
    } elseif ($msg) $bar .= '<span>' . h($msg) . '</span>';
}
$bar .= '<button type="button" class="alt" data-print>Save as PDF / Print</button>' . ($wa ? '<a class="b alt" href="' . h($wa) . '" target="_blank" rel="noopener">Ask on WhatsApp</a>' : '') . '</div></div>';
render_document($D, $bar);
