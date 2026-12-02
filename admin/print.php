<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
require_once ROOT . '/includes/documents.php';
$me = require_role('admin');
$type = in_array(input('t'), ['quote', 'invoice', 'receipt', 'voucher'], true) ? input('t') : '';
$id = (int) input('id');
$D = $type ? load_document($type, $id) : null;
if (!$D) { http_response_code(404); exit('Document not found.'); }
$link = doc_link($type, $id);
$back = url('admin/booking.php?id=' . (int) $D['b']['id']);
$toolbar = '<div class="bar"><div><a class="b alt" href="' . h($back) . '">← Back to booking</a> &nbsp;<b>Preview</b> · this is exactly what the client sees</div>'
    . '<div class="acts"><button type="button" data-print>Print / Save as PDF</button><a class="b alt" href="' . h($link) . '" target="_blank" rel="noopener">Open client link</a></div></div>';
render_document($D, $toolbar);
