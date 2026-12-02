<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('admin');
$dests = array_column(rows('SELECT id, name FROM destinations ORDER BY sort, name'), 'name', 'id');
$id = (int) input('id');
$money = fn($v) => ($v === '' || $v === null) ? null : round((float) str_replace(',', '', (string) $v), 2);

if (is_post()) {
    csrf_check();
    $do = input('do');
    if ($do === 'save') {
        $data = [
            'name' => mb_substr(input('name'), 0, 160), 'destination_id' => isset($dests[(int) input('destination_id')]) ? (int) input('destination_id') : null,
            'kind' => mb_substr(input('kind'), 0, 30) ?: null, 'meal_plan' => mb_substr(input('meal_plan'), 0, 60) ?: null,
            'contact' => mb_substr(input('contact'), 0, 120) ?: null, 'phone' => mb_substr(input('phone'), 0, 40) ?: null,
            'email' => filter_var(input('email'), FILTER_VALIDATE_EMAIL) ? input('email') : null, 'notes' => mb_substr(input('notes'), 0, 2000) ?: null,
            'active' => isset($_POST['active']) ? 1 : 0, 'updated_at' => now(),
        ];
        if ($data['name'] === '') { flash('error', 'Give the hotel a name.'); redirect('admin/hotels.php' . ($id ? '?id=' . $id : '')); }
        if ($id) { update('hotels', $id, $data); audit('update', 'hotels', $id, ['name' => $data['name'], 'type' => 'hotel']); }
        else { $id = insert('hotels', $data + ['created_at' => now()]); audit('create', 'hotels', $id, ['name' => $data['name'], 'type' => 'hotel']); }

        // seasons: existing rows (r_id[]) + new rows; empty label = delete
        $ids = (array) ($_POST['r_id'] ?? []);
        $n = 0; $bad = 0;
        foreach ((array) ($_POST['r_label'] ?? []) as $i => $label) {
            $label = mb_substr(trim((string) $label), 0, 60);
            $rid = (int) ($ids[$i] ?? 0);
            $from = (string) ($_POST['r_from'][$i] ?? ''); $to = (string) ($_POST['r_to'][$i] ?? '');
            if ($label === '' && !$from) { if ($rid && can_delete()) q('DELETE FROM hotel_rates WHERE id = ? AND hotel_id = ?', [$rid, $id]); continue; }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from) { $bad++; continue; }
            $row = ['hotel_id' => $id, 'label' => $label ?: 'Season', 'date_from' => $from, 'date_to' => $to,
                'currency' => ($_POST['r_cur'][$i] ?? 'USD') === 'KES' ? 'KES' : 'USD', 'meal_plan' => mb_substr(trim((string) ($_POST['r_meal'][$i] ?? '')), 0, 60) ?: null];
            foreach (['res_pps', 'res_single', 'res_child', 'nr_pps', 'nr_single', 'nr_child'] as $c) $row[$c] = $money($_POST['r_' . $c][$i] ?? '');
            if ($rid) q('UPDATE hotel_rates SET label=?, date_from=?, date_to=?, currency=?, meal_plan=?, res_pps=?, res_single=?, res_child=?, nr_pps=?, nr_single=?, nr_child=? WHERE id = ? AND hotel_id = ?',
                [$row['label'], $from, $to, $row['currency'], $row['meal_plan'], $row['res_pps'], $row['res_single'], $row['res_child'], $row['nr_pps'], $row['nr_single'], $row['nr_child'], $rid, $id]);
            else insert('hotel_rates', $row);
            $n++;
        }
        flash($bad ? 'error' : 'ok', 'Hotel saved' . ($n ? " with $n season" . ($n > 1 ? 's' : '') : '') . '.' . ($bad ? " $bad season row(s) skipped — check the dates (from must be before to)." : ''));
        redirect('admin/hotels.php?id=' . $id);
    }
    if ($do === 'delete' && $id) {
        require_delete('admin/hotels.php?id=' . $id);
        $name = (string) val('SELECT name FROM hotels WHERE id = ?', [$id]);
        q('DELETE FROM hotel_rates WHERE hotel_id = ?', [$id]);
        q('DELETE FROM hotels WHERE id = ?', [$id]);
        audit('delete', 'hotels', $id, ['name' => $name, 'type' => 'hotel']);
        flash('ok', 'Hotel deleted.');
        redirect('admin/hotels.php');
    }
    redirect('admin/hotels.php');
}

$h = $id ? row('SELECT * FROM hotels WHERE id = ?', [$id]) : null;
if ($id && !$h) redirect('admin/hotels.php');

if (!$h && input('new') !== '1') {
    $list = rows('SELECT h.*, d.name dest, (SELECT COUNT(*) FROM hotel_rates r WHERE r.hotel_id = h.id) seasons,
        (SELECT MAX(date_to) FROM hotel_rates r WHERE r.hotel_id = h.id) rates_until FROM hotels h LEFT JOIN destinations d ON d.id = h.destination_id ORDER BY d.name, h.name');
    admin_header('Hotels & camps', 'hotels');
    ?>
    <p class="muted">Your accommodation price list, with <b>net</b> (supplier) rates per person per night by season. Quotes add your markup on top automatically.</p>
    <div class="toolbar"><span></span><a class="btn" href="<?= url('admin/hotels.php?new=1') ?>"><?= icon('plus', 18) ?> Add hotel or camp</a></div>
    <?php if (!$list): ?><div class="card empty-state"><p><b>No hotels yet.</b><br><span class="muted">Add the lodges and camps you book most, with their season rates.</span></p></div><?php else: ?>
    <div class="card table-wrap"><table class="table">
      <thead><tr><th>Hotel / camp</th><th>Destination</th><th>Seasons</th><th>Rates loaded until</th><th></th></tr></thead><tbody>
      <?php foreach ($list as $r): $stale = !$r['rates_until'] || $r['rates_until'] < date('Y-m-d', time() + 60 * 86400); ?>
        <tr><td data-l="Hotel"><strong><?= h($r['name']) ?></strong><?= $r['active'] ? '' : ' <span class="pill">Hidden</span>' ?><br><span class="muted small"><?= h(trim($r['kind'] . ' · ' . $r['meal_plan'], ' ·')) ?></span></td>
        <td data-l="Destination"><?= h((string) $r['dest']) ?></td><td data-l="Seasons"><?= (int) $r['seasons'] ?></td>
        <td data-l="Rates until"><?= $r['rates_until'] ? h(fdate($r['rates_until'])) : '—' ?><?= $stale ? ' <span class="pill warn">Update soon</span>' : '' ?></td>
        <td class="right"><a class="btn ghost sm" href="<?= url('admin/hotels.php?id=' . (int) $r['id']) ?>"><?= icon('edit', 16) ?> Edit</a></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif;
    admin_footer();
    exit;
}

$rates = $h ? rows('SELECT * FROM hotel_rates WHERE hotel_id = ? ORDER BY date_from', [$id]) : [];
$rates[] = []; $rates[] = []; // two blank rows for new seasons
admin_header($h ? $h['name'] : 'New hotel or camp', 'hotels');
?>
<p><a href="<?= url('admin/hotels.php') ?>">← All hotels</a></p>
<form method="post" class="form">
  <?= csrf_field() ?><input type="hidden" name="do" value="save">
  <section class="card">
    <h2 class="card-title">Details</h2>
    <div class="grid2">
      <label>Name<input name="name" value="<?= h($h['name'] ?? '') ?>" required maxlength="160" placeholder="e.g. Mara Serena Safari Lodge"></label>
      <label>Destination<select name="destination_id"><option value="">—</option><?php foreach ($dests as $k => $n): ?><option value="<?= $k ?>" <?= (int) ($h['destination_id'] ?? 0) === $k ? 'selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select></label>
      <label>Type<input name="kind" value="<?= h($h['kind'] ?? '') ?>" list="hkinds" placeholder="Lodge, Tented camp, Hotel, Resort"><datalist id="hkinds"><option value="Lodge"><option value="Tented camp"><option value="Hotel"><option value="Beach resort"></datalist></label>
      <label>Usual meal plan<input name="meal_plan" value="<?= h($h['meal_plan'] ?? '') ?>" list="meals" placeholder="Full board"><datalist id="meals"><option value="Full board"><option value="Half board"><option value="Bed &amp; breakfast"><option value="All inclusive"><option value="Game package"></datalist></label>
      <label>Reservations contact<input name="contact" value="<?= h($h['contact'] ?? '') ?>"></label>
      <label>Phone<input name="phone" value="<?= h($h['phone'] ?? '') ?>"></label>
      <label>Reservations email <span class="opt">(shown on vouchers)</span><input name="email" type="email" value="<?= h($h['email'] ?? '') ?>"></label>
      <label class="check" style="align-self:end"><input type="checkbox" name="active" value="1" <?= ($h['active'] ?? 1) ? 'checked' : '' ?>> Available for quotes</label>
    </div>
    <label>Notes <span class="opt">(private: child age limits, cancellation terms…)</span><textarea name="notes" rows="2"><?= h($h['notes'] ?? '') ?></textarea></label>
  </section>
  <section class="card table-wrap">
    <div class="card-head"><h2>Season rates — net, per person per night</h2></div>
    <p class="muted small" style="padding:0 22px">Single = the <b>supplement</b> added for a person in a room alone. Child = price per child. <?= can_delete() ? 'Clear a row\'s name and dates to delete it. ' : '' ?>Overlapping seasons: the one that starts later wins (handy for festive peaks).</p>
    <div class="rates-scroll"><table class="table rates">
      <thead><tr><th>Season</th><th>From</th><th>To</th><th>Cur.</th><th>Meal plan</th><th colspan="3" class="grp">Resident</th><th colspan="3" class="grp">Non-resident</th></tr>
      <tr class="sub"><th></th><th></th><th></th><th></th><th></th><th>Sharing</th><th>Single +</th><th>Child</th><th>Sharing</th><th>Single +</th><th>Child</th></tr></thead>
      <tbody>
      <?php foreach ($rates as $r): ?>
        <tr><td><input type="hidden" name="r_id[]" value="<?= (int) ($r['id'] ?? 0) ?>"><input name="r_label[]" value="<?= h($r['label'] ?? '') ?>" list="seasons" placeholder="High"></td>
        <td><input type="date" name="r_from[]" value="<?= h($r['date_from'] ?? '') ?>"></td><td><input type="date" name="r_to[]" value="<?= h($r['date_to'] ?? '') ?>"></td>
        <td><select name="r_cur[]"><option <?= ($r['currency'] ?? 'USD') === 'USD' ? 'selected' : '' ?>>USD</option><option <?= ($r['currency'] ?? '') === 'KES' ? 'selected' : '' ?>>KES</option></select></td>
        <td><input name="r_meal[]" value="<?= h($r['meal_plan'] ?? '') ?>" list="meals" placeholder="<?= h($h['meal_plan'] ?? 'Full board') ?>"></td>
        <?php foreach (['res_pps', 'res_single', 'res_child', 'nr_pps', 'nr_single', 'nr_child'] as $c): ?><td><input name="r_<?= $c ?>[]" inputmode="decimal" value="<?= isset($r[$c]) && $r[$c] !== null ? h(rtrim(rtrim((string) $r[$c], '0'), '.')) : '' ?>"></td><?php endforeach; ?></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <datalist id="seasons"><option value="Low"><option value="Mid"><option value="High"><option value="Peak"><option value="Festive"></datalist>
  </section>
  <div class="actions"><button class="btn"><?= icon('check', 18) ?> Save hotel &amp; rates</button></div>
</form>
<?php if ($h): ?>
<?php if (can_delete()): ?><form method="post" data-confirm="Delete this hotel and all its rates? Quotes already made are not affected."><?= csrf_field() ?><input type="hidden" name="do" value="delete"><button class="btn ghost sm danger-text">Delete hotel</button></form><?php endif; ?>
<?php endif;
admin_footer();
