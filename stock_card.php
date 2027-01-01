<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'STORES', 'DISPENSER', 'NURSE', 'RECEIVER', 'MANAGER']);
$everywhere = sees_everything($user);
$place = $everywhere ? (get_int('location') ?? (int) main_store()['id']) : (int) $user['location_id'];
$medicineId = get_int('medicine');
$start = get_date('start', date('Y-m-d', strtotime('-90 days')));
$end = get_date('end', today());
$back = "stock_card.php?location=$place&medicine=$medicineId&start=$start&end=$end";
handle_post(['reverse' => function () use ($user, $back) {
    reverse_movement($user, (int) post('movement'), post('reason'));
    return ['The entry was reversed. Both entries stay on the card.', $back];
}]);
$medicine = $medicineId ? one('SELECT * FROM medicines WHERE id = ?', [$medicineId]) : null;
if ($medicine && get_text('format') === 'csv') {
    $card = stock_card($place, $medicineId, $start, $end);
    audit($user, 'Download report', 'stock card', medicine_label($medicine) . ", $start to $end");
    $columns = array_fill_keys(['Date', 'Reference', 'Entry', 'Batch', 'In', 'Out', 'Balance', 'Entered by', 'Remarks'], '');
    send_csv("stock_card_{$medicine['code']}_{$start}_to_{$end}", $columns, [[$start, '', 'Opening balance', '', '', '', $card['opening'], '', ''], ...array_map(fn($r) => [
        $r['occurred_at'], $r['reference'], MOVEMENT_NAMES[$r['kind']], $r['batch_number'], $r['quantity'] > 0 ? $r['quantity'] : '', $r['quantity'] < 0 ? -$r['quantity'] : '',
        $r['balance'], $r['full_name'], trim(($r['reverses_id'] ? 'Reversal. ' : '') . $r['reason'])], $card['rows'])]);
}
page_start('Stock card' . ($medicine ? ': ' . medicine_label($medicine) : ''), $medicine ? '' : 'Choose a medicine to see its card.');
?>
<form class="inline">
    <?php if ($everywhere): ?><label>Location <select name="location"><?= options(location_options(), $place, null) ?></select></label><?php endif ?>
    <label>Medicine <select name="medicine" required><?= options(medicine_options(), $medicineId) ?></select></label>
    <label>From <input type="date" name="start" value="<?= e($start) ?>"></label><label>To <input type="date" name="end" value="<?= e($end) ?>"></label>
    <button>Show</button><button class="second" name="format" value="csv">Download CSV</button><button type="button" class="second" data-print>Print</button>
</form>
<?php
if ($medicine) {
    $card = stock_card($place, $medicineId, $start, $end);
    $name = val('SELECT name FROM locations WHERE id = ?', [$place]);
    echo '<dl class="facts"><div><dt>Location</dt><dd>' . e($name) . '</dd></div><div><dt>Unit of issue</dt><dd>' . e($medicine['unit']) . '</dd></div><div><dt>Opening balance</dt><dd>'
        . n($card['opening']) . '</dd></div><div><dt>Closing balance</dt><dd>' . n($card['closing']) . '</dd></div></dl>';
    $rows = array_map(function ($r) use ($user) {
        $note = e(trim(($r['reverses_id'] ? 'Reversal. ' : '') . $r['reason']));
        if ($r['reversal_id']) {
            $note .= ' <span class="badge bad">Reversed</span>';
        } elseif ($user['role'] === 'PHARMACIST' && !$r['reverses_id'] && in_array($r['kind'], ['RECEIPT', 'OPENING', 'DISPENSE'], true) && $r['user_id'] != $user['id']) {
            $note .= '<details><summary>Correct</summary><form method="post" class="inline">' . form_token('reverse') . '<input type="hidden" name="movement" value="' . $r['id']
                . '"><label>Reason<input name="reason" required maxlength="250"></label><button class="danger" data-confirm="Reverse this entry?">Reverse</button></form></details>';
        }
        $reference = $r['prescription_id'] && can_dispense($user) ? '<a href="prescription.php?id=' . $r['prescription_id'] . '">' . e($r['reference']) . '</a>' : e($r['reference']);
        return [dt($r['occurred_at']), html($reference), MOVEMENT_NAMES[$r['kind']], $r['batch_number'], $r['quantity'] > 0 ? $r['quantity'] : '', $r['quantity'] < 0 ? -$r['quantity'] : '', $r['balance'], $r['full_name'], html($note)];
    }, $card['rows']);
    table(['Date' => '', 'Voucher or reference' => '', 'Entry' => '', 'Batch' => '', 'In' => 'n', 'Out' => 'n', 'Balance' => 'n', 'Entered by' => '', 'Remarks' => ''], $rows, 'No entries in this period.');
}
page_end();
