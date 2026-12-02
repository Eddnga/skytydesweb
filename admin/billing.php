<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('admin');

$fields = [
    'Company on documents' => [
        ['company', 'text', 'Registered business name', 'SkyTydes Safaris'],
        ['kra_pin', 'text', 'KRA PIN', ''],
        ['address', 'textarea', 'Address on documents', "Mobil Plaza, Muthaiga\nP.O. Box 64364 – 00620, Nairobi, Kenya"],
        ['phones', 'text', 'Phone numbers on documents', '+254 723 022 702 · +254 713 716 986'],
        ['email', 'text', 'Email on documents', 'info@skytydessafaris.com'],
    ],
    'Pricing & tax' => [
        ['markup', 'number', 'Default markup on net prices (%)', '20'],
        ['usd_kes', 'number', 'Exchange rate: 1 USD = ? KES', '130'],
        ['vat_registered', 'bool', 'SkyTydes is VAT-registered (adds VAT to new quotes)', '0'],
        ['vat_rate', 'number', 'VAT rate (%)', '16'],
        ['vat_mode', 'select', 'New quotes: VAT is…', 'exclusive'],
        ['currency', 'select', 'Default currency for new quotes', 'USD'],
    ],
    'Payments' => [
        ['deposit_pct', 'number', 'Deposit to confirm a booking (%)', '30'],
        ['due_days', 'number', 'Invoices due after (days)', '14'],
        ['quote_days', 'number', 'Quotes valid for (days)', '14'],
        ['mpesa', 'textarea', 'M-Pesa details', "Paybill: [NUMBER]\nAccount: your invoice number"],
        ['bank', 'textarea', 'Bank details', "Bank: [BANK NAME]\nAccount name: SkyTydes Safaris\nAccount no: [NUMBER]\nBranch: [BRANCH] · SWIFT: [CODE]"],
    ],
    'Wording' => [
        ['quote_terms', 'textarea', 'Quotation terms', default_terms('quote')],
        ['invoice_terms', 'textarea', 'Invoice terms', default_terms('invoice')],
        ['voucher_note', 'textarea', 'Note on vouchers', 'Please present this voucher on arrival. All services listed are prepaid by SkyTydes Safaris unless stated. Extras (drinks, laundry, tips) are payable directly.'],
        ['prefix_quote', 'text', 'Quote number prefix', 'Q'],
        ['prefix_invoice', 'text', 'Invoice number prefix', 'INV'],
        ['prefix_voucher', 'text', 'Voucher number prefix', 'V'],
    ],
];
$selects = ['vat_mode' => ['exclusive' => 'Added on top of prices', 'inclusive' => 'Already included in prices', 'none' => 'Not charged'], 'currency' => ['USD' => 'USD', 'KES' => 'KES']];

if (is_post()) {
    csrf_check();
    $changed = [];
    foreach ($fields as $group) foreach ($group as [$k, $type, $label, $def]) {
        $v = $type === 'bool' ? (isset($_POST[$k]) ? '1' : '0') : trim((string) input($k));
        if ($type === 'number') $v = $v === '' ? '' : (string) max(0, min(1000000, (float) str_replace(',', '', $v)));
        if ($type === 'select' && !isset($selects[$k][$v])) $v = $def;
        if (str_starts_with($k, 'prefix_')) $v = strtoupper(preg_replace('/[^A-Za-z]/', '', $v)) ?: $def;
        $v = mb_substr($v, 0, 3000);
        if ($v !== bsetting($k, $def)) $changed[] = $label;
        set_setting('bill_' . $k, $v);
    }
    audit('update', 'settings', null, ['changed' => $changed ? array_map(fn($c) => 'billing: ' . $c, $changed) : ['nothing (saved again)']]);
    flash('ok', 'Billing settings saved.');
    redirect('admin/billing.php');
}

admin_header('Billing settings', 'billing');
?>
<p class="muted">What appears on your quotations, invoices and vouchers. Replace anything in [BRACKETS] with your real details before sending documents.</p>
<form method="post" class="form">
  <?= csrf_field() ?>
  <div class="cols">
  <?php foreach ($fields as $g => $list): ?>
    <section class="card">
      <h2 class="card-title"><?= h($g) ?></h2>
      <?php foreach ($list as [$k, $type, $label, $def]): $v = bsetting($k, $def); ?>
        <?php if ($type === 'bool'): ?><label class="check"><input type="checkbox" name="<?= h($k) ?>" value="1" <?= $v === '1' ? 'checked' : '' ?>> <?= h($label) ?></label>
        <?php elseif ($type === 'textarea'): ?><label><?= h($label) ?><textarea name="<?= h($k) ?>" rows="<?= substr_count($v, "\n") + 2 ?>"><?= h($v) ?></textarea></label>
        <?php elseif ($type === 'select'): ?><label><?= h($label) ?><select name="<?= h($k) ?>"><?php foreach ($selects[$k] as $o => $ol): ?><option value="<?= h($o) ?>" <?= $o === $v ? 'selected' : '' ?>><?= h($ol) ?></option><?php endforeach; ?></select></label>
        <?php else: ?><label><?= h($label) ?><input name="<?= h($k) ?>" value="<?= h($v) ?>" <?= $type === 'number' ? 'inputmode="decimal"' : '' ?>></label><?php endif; ?>
      <?php endforeach; ?>
      <?php if ($g === 'Pricing & tax'): ?><p class="hint">eTIMS: issue the invoice on KRA's eTIMS (portal or app) and paste its invoice number into the SkyTydes invoice — it's then printed on the document. Direct submission from this dashboard needs KRA OSCU credentials.</p><?php endif; ?>
    </section>
  <?php endforeach; ?>
  </div>
  <div class="actions"><button class="btn"><?= icon('check', 18) ?> Save billing settings</button></div>
</form>
<?php admin_footer();
