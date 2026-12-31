<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'STORES', 'DISPENSER', 'NURSE', 'RECEIVER', 'MANAGER']);
$everywhere = sees_everything($user);
$place = $everywhere ? get_int('location') : (int) $user['location_id'];
$medicineId = get_int('medicine');
$rows = stock_on_hand($place, $medicineId);
$columns = ['Location' => '', 'Medicine' => '', 'Unit' => '', 'Batch' => '', 'Expires' => '', 'State' => '', 'Quantity' => 'n'];
$data = array_map(function ($r) {
    $state = $r['status'] === 'BLOCKED' ? badge('BLOCKED') : ($r['expiry_date'] <= today() ? '<span class="badge bad">Expired</span>' : badge('USABLE'));
    return [$r['location'], link_to("stock_card.php?location={$r['location_id']}&medicine={$r['medicine_id']}", $r['label']), $r['unit'], $r['number'], d($r['expiry_date']),
        html($state), html(($r['quantity'] < 0 ? '<span class="strong">' : '<span>') . n($r['quantity']) . '</span>')];
}, $rows);
if (get_text('format') === 'csv') {
    send_csv('stock_' . today(), $columns, array_map(fn($row, $r) => [...array_slice($row, 0, 6), $r['quantity']], $data, $rows));
}
page_start('Stock', 'Balances now, by batch. Select a medicine to open its stock card.');
?>
<form class="inline">
    <?php if ($everywhere): ?><label>Location <select name="location" data-submit><?= options(location_options(), $place, 'All locations') ?></select></label><?php endif ?>
    <label>Medicine <select name="medicine" data-submit><?= options(medicine_options(), $medicineId, 'All medicines') ?></select></label>
    <button class="second">Show</button><button class="second" name="format" value="csv">Download CSV</button>
</form>
<?php
table($columns, $data, 'No stock is recorded here.');
page_end();
