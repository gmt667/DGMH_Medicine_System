<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'DISPENSER', 'NURSE']);
$patientId = get_int('patient') ?? 0;
$patient = one('SELECT * FROM patients WHERE id = ?', [$patientId]);
if (!$patient || !may_open_patient($user, $patientId)) {
    not_found('patient');
}
handle_post(['save' => function () use ($user, $patientId) {
    $id = create_prescription($user, $patientId, post('prescriber'), posted_rows(), post('written_on'), post('confirm_repeat') === '1');
    return ['The prescription was saved. Check the batches below before you give the medicine.', "prescription.php?id=$id"];
}]);
page_start('Enter a prescription', "For {$patient['name']}, {$patient['number']}. Copy exactly what the prescriber wrote.");
?>
<form method="post" class="box">
    <?= form_token('save') ?>
    <div class="grid">
    <?= field('Prescriber', 'prescriber', 'text', '', 'required maxlength="100"') ?>
    <?= field('Date on the prescription', 'written_on', 'date', today(), 'required max="' . today() . '"') ?>
    </div>
    <?= medicine_rows('Total quantity prescribed', true) ?>
    <?php if ($FORM_ERROR && str_contains($FORM_ERROR, 'tick the box')): ?>
    <label class="check"><input type="checkbox" name="confirm_repeat" value="1">This is a new prescription, not a repeat of the earlier one</label>
    <?php endif ?>
    <div class="actions"><button>Save prescription</button><a href="patient.php?id=<?= $patientId ?>">Cancel</a></div>
</form>
<?php page_end();
