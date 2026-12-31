<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'DISPENSER', 'NURSE']);
if (!can_dispense($user)) {
    stop(403, 'You cannot open this page', 'Your account has no dispensing location.');
}
page_start('Medicine still owed', 'Prescriptions at ' . $user['location_name'] . ' that were not filled completely.');
$rows = [];
foreach (all("SELECT p.*, t.number AS patient_number, t.name AS patient FROM prescriptions p JOIN patients t ON t.id = p.patient_id WHERE p.status = 'OPEN' AND p.location_id = ? ORDER BY p.id LIMIT 200", [$user['location_id']]) as $p) {
    $owed = array_filter(prescription_lines((int) $p['id']), fn($l) => $l['owed'] > 0);
    $ready = (bool) array_filter($owed, fn($l) => usable_stock((int) $user['location_id'], (int) $l['medicine_id']) > 0);
    $rows[] = [link_to("prescription.php?id={$p['id']}", $p['number']), d($p['written_on']), $p['patient_number'], $p['patient'],
        implode('; ', array_map(fn($l) => "{$l['owed']} {$l['label']}", $owed)), html($ready ? '<span class="badge good">Stock available</span>' : '<span class="badge bad">Out of stock</span>')];
}
table(['Prescription' => '', 'Written' => '', 'Patient number' => '', 'Patient' => '', 'Owed' => '', 'Stock' => ''], $rows, 'Nobody is waiting for medicine.');
page_end();
