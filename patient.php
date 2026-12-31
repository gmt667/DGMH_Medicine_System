<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'DISPENSER', 'NURSE']);
$id = get_int('id') ?? 0;
$patient = one('SELECT p.*, l.name AS location FROM patients p JOIN locations l ON l.id = p.location_id WHERE p.id = ?', [$id]);
if (!$patient || !may_open_patient($user, $id)) {
    not_found('patient');
}
audit($user, 'Open patient history', $patient['number']);
page_start($patient['name'], 'Opening this page is recorded in the activity log.');
?>
<dl class="facts">
    <div><dt>Patient number</dt><dd><?= e($patient['number']) ?></dd></div>
    <div><dt>Sex</dt><dd><?= $patient['sex'] === 'F' ? 'Female' : 'Male' ?></dd></div>
    <div><dt>Year of birth</dt><dd><?= e($patient['birth_year']) ?></dd></div>
    <div><dt>Registered at</dt><dd><?= e($patient['location']) ?></dd></div>
</dl>
<div class="actions"><a class="button" href="prescription_new.php?patient=<?= $id ?>">Enter a prescription</a></div>
<h2>Prescriptions</h2>
<?php
table(['Number' => '', 'Written' => '', 'Prescriber' => '', 'Location' => '', 'State' => ''], array_map(fn($p) => [
    link_to("prescription.php?id={$p['id']}", $p['number']), d($p['written_on']), $p['prescriber'], $p['location'], html(badge($p['status'])),
], all('SELECT p.*, l.name AS location FROM prescriptions p JOIN locations l ON l.id = p.location_id WHERE p.patient_id = ? ORDER BY p.id DESC', [$id])), 'No prescriptions yet.');
echo '<h2>Medicines received</h2>';
table(['Date' => '', 'Medicine' => '', 'Batch' => '', 'Quantity' => 'n', 'Location' => '', 'Dispensed by' => '', 'Collected by' => '', 'Notes' => ''], array_map('received_row', array_reverse(dispensing_register('2000-01-01', '2100-01-01', null, null, $id))), 'No medicine has been given yet.');
page_end();

function received_row(array $r): array
{
    $notes = array_filter([$r['reversed'] ? 'Reversed' : '', $r['brought_back'] > 0 ? "{$r['brought_back']} brought back" : '', $r['was_offline'] ? 'Entered offline' : '']);
    return [dt($r['occurred_at']), $r['label'], $r['batch_number'], $r['quantity'], $r['location'], $r['dispenser'], collector($r), implode(', ', $notes)];
}
