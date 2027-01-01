<?php
// Labels to attach to the medicine. Before handover they use the batches shown
// on the prescription page; afterwards they can be printed again.
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'DISPENSER', 'NURSE']);
$labels = [];
if ($handover = get_int('handover')) {
    $rx = one('SELECT p.*, h.location_id AS given_at, h.occurred_at FROM handovers h JOIN prescriptions p ON p.id = h.prescription_id WHERE h.id = ?', [$handover]);
    $labels = with_labels(all('SELECT d.quantity, l.instructions, b.number, b.expiry_date, m.name, m.strength, m.form, m.unit FROM dispensings d JOIN prescription_lines l ON l.id = d.line_id
        JOIN batches b ON b.id = d.batch_id JOIN medicines m ON m.id = b.medicine_id
        WHERE d.handover_id = ? AND NOT EXISTS (SELECT 1 FROM stock_movements s WHERE s.dispensing_id = d.id AND s.reverses_id IS NOT NULL) ORDER BY d.id', [$handover]));
} elseif (($id = get_int('prescription')) && can_dispense($user)) {
    $rx = one("SELECT p.* FROM prescriptions p WHERE p.id = ? AND p.status = 'OPEN'", [$id]);
    foreach ($rx ? prescription_lines($id) : [] as $line) {
        foreach (fefo((int) $user['location_id'], (int) $line['medicine_id'], $line['owed'])['plan'] as $p) {
            $labels[] = ['quantity' => $p['quantity'], 'number' => $p['batch']['number'], 'expiry_date' => $p['batch']['expiry_date']] + $line;
        }
    }
}
if (empty($rx) || !may_open_patient($user, (int) $rx['patient_id'])) {
    not_found('label');
}
$patient = one('SELECT * FROM patients WHERE id = ?', [$rx['patient_id']]);
$place = val('SELECT name FROM locations WHERE id = ?', [$rx['given_at'] ?? $user['location_id']]);
audit($user, 'Print label', $rx['number'], count($labels) . ' label(s)');
page_start('Medicine labels', "Prescription {$rx['number']}. Compare each label with the prescription before you attach it.");
if (!$labels) {
    echo '<p class="empty">There is no medicine to label.</p>';
    page_end();
    exit;
}
echo '<div class="actions"><button type="button" data-print>Print</button></div><div class="labels">';
foreach ($labels as $l) {
    echo '<section class="med-label"><div class="top">' . e($place) . '<br><strong>' . e($patient['name']) . '</strong>, ' . e($patient['number']) . '</div><div class="what">' . e($l['label']) . '</div><div>Quantity: <strong>'
        . n($l['quantity']) . '</strong> (' . e($l['unit']) . ')</div><div class="how">How to take: ' . ($l['instructions'] !== '' ? '<strong>' . e($l['instructions']) . '</strong>' : '<span class="line"></span><span class="line"></span>')
        . '</div><div class="foot">Batch ' . e($l['number']) . ', expires ' . d($l['expiry_date']) . '. ' . e($rx['number']) . ', ' . d($rx['occurred_at'] ?? now()) . '<br>Keep out of the reach of children.</div></section>';
}
echo '</div>';
page_end();
