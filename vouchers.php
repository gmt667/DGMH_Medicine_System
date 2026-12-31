<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'STORES', 'DISPENSER', 'NURSE', 'RECEIVER', 'MANAGER']);
$params = [];
$where = '1 = 1';
if (!sees_everything($user)) {
    $where = '(v.source_id = ? OR v.destination_id = ?)';
    $params = [$user['location_id'], $user['location_id']];
}
$status = get_text('status');
if (isset(STATUS_NAMES[$status])) {
    $where .= ' AND v.status = ?';
    $params[] = $status;
}
$rows = all("SELECT v.*, s.name AS source, d.name AS destination, u.full_name FROM vouchers v JOIN locations s ON s.id = v.source_id JOIN locations d ON d.id = v.destination_id
    JOIN users u ON u.id = v.requested_by WHERE $where ORDER BY v.id DESC LIMIT 300", $params);
page_start('Vouchers', 'Requisition and Issue Vouchers (RIV) and returns to the main store.');
echo '<div class="actions">';
if (in_array($user['role'], COUNTER_ROLES, true) && $user['location_id']) {
    echo '<a class="button" href="voucher_new.php">Request medicine</a><a class="button second" href="return_new.php">Return medicine to store</a>';
}
echo '</div><form class="inline"><label>Stage <select name="status" data-submit>'
    . options(array_map(fn($s) => $s[0], array_intersect_key(STATUS_NAMES, array_flip(['REQUESTED', 'APPROVED', 'TRANSIT', 'DISCREPANCY', 'RECEIVED', 'CLOSED', 'REJECTED']))), $status, 'All stages')
    . '</select></label><button class="second">Show</button></form>';
table(['Number' => '', 'Type' => '', 'From' => '', 'To' => '', 'Requested' => '', 'By' => '', 'Stage' => ''], array_map(fn($v) => [
    link_to("voucher.php?id={$v['id']}", $v['number']), $v['kind'] === 'RIV' ? 'RIV' : 'Return', $v['source'], $v['destination'], dt($v['requested_at']), $v['full_name'],
    html(badge($v['status']) . ($v['status'] === 'TRANSIT' && strtotime($v['issued_at']) < time() - OVERDUE_DAYS * 86400 ? ' <span class="badge bad">Overdue</span>' : '')),
], $rows), 'No vouchers at this stage.');
page_end();
