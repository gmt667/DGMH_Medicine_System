<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'STORES', 'MANAGER']);
$medicineId = get_int('medicine');
$params = [];
$where = filter('b.medicine_id', $medicineId, $params);
$rows = with_labels(all("SELECT b.*, m.name, m.strength, m.form, (SELECT COALESCE(SUM(quantity), 0) FROM stock_movements s WHERE s.batch_id = b.id) AS total
    FROM batches b JOIN medicines m ON m.id = b.medicine_id WHERE 1 = 1 $where ORDER BY m.name, m.strength, b.expiry_date LIMIT 500", $params));
page_start('Batches and trace', 'Open a batch to see every place and patient it reached.');
echo '<form class="inline"><label>Medicine <select name="medicine" data-submit>' . options(medicine_options(), $medicineId, 'All medicines') . '</select></label><button class="second">Show</button></form>';
table(['Batch' => '', 'Medicine' => '', 'Expires' => '', 'Supplier' => '', 'On hand everywhere' => 'n', 'State' => ''], array_map(fn($b) => [
    link_to("trace.php?batch={$b['id']}", $b['number']), $b['label'], d($b['expiry_date']), $b['supplier'], $b['total'],
    html($b['status'] === 'BLOCKED' ? badge('BLOCKED') : ($b['expiry_date'] <= today() ? '<span class="badge bad">Expired</span>' : badge('USABLE'))),
], $rows));
page_end();
