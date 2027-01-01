<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'DISPENSER', 'NURSE']);
$id = get_int('id') ?? 0;
$patient = one('SELECT p.*, l.name AS location FROM patients p JOIN locations l ON l.id = p.location_id WHERE p.id = ?', [$id]);
if (!$patient || !may_open_patient($user, $id)) {
    not_found('patient');
}
handle_post(['correct' => function () use ($user, $id) {
    correct_patient($user, $id, post('name'), post('sex'), post('birth_year'), post('reason'));
    return ['The details were corrected.', "patient.php?id=$id"];
}]);
audit($user, 'Open patient history', $patient['number']);
page_start($patient['name'], 'Opening this page is recorded in the activity log.');
?>
<dl class="facts">
    <div><dt>Patient number</dt><dd><?= e($patient['number']) ?></dd></div>
    <div><dt>Sex</dt><dd><?= $patient['sex'] === 'F' ? 'Female' : 'Male' ?></dd></div>
    <div><dt>Year of birth</dt><dd><?= e($patient['birth_year']) ?></dd></div>
    <div><dt>Registered at</dt><dd><?= e($patient['location']) ?></dd></div>
</dl>
<div class="actions"><a class="button" href="prescription_new.php?patient=<?= $id ?>">Enter a prescription</a><button type="button" class="second" data-print>Print</button></div>
<?php if ($user['role'] === 'PHARMACIST' || $patient['location_id'] == $user['location_id']): ?>
<details<?= $FORM_ERROR ? ' open' : '' ?>><summary>Correct the patient’s details</summary>
<form method="post" class="box">
    <?= form_token('correct') ?>
    <div class="grid">
    <?= field('Name', 'name', 'text', $patient['name'], 'required maxlength="120" autocomplete="off"') . choice('Sex', 'sex', ['F' => 'Female', 'M' => 'Male'], $patient['sex'])
        . field('Year of birth', 'birth_year', 'number', $patient['birth_year'], 'required min="1900" max="' . date('Y') . '"') . field('Reason', 'reason', 'text', '', 'required maxlength="200"', 'For example: spelling mistake') ?>
    </div>
    <div class="actions"><button>Save correction</button></div>
</form></details>
<?php endif ?>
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
