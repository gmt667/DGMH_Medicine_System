<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'DISPENSER', 'NURSE']);
$id = get_int('id') ?? 0;
$rx = one('SELECT p.*, l.name AS location, u.full_name AS entered FROM prescriptions p JOIN locations l ON l.id = p.location_id JOIN users u ON u.id = p.entered_by WHERE p.id = ?', [$id]);
if (!$rx || !may_open_patient($user, (int) $rx['patient_id'])) {
    not_found('prescription');
}
$patient = one('SELECT * FROM patients WHERE id = ?', [$rx['patient_id']]);
$here = "prescription.php?id=$id";
handle_post([
    'dispense' => function () use ($user, $id, $here) {
        $items = [];
        foreach (post_list('give') as $key => $quantity) {
            [$line, $batch] = explode('-', $key) + [1 => ''];
            $items[] = ['line' => $line, 'batch' => $batch, 'quantity' => $quantity];
        }
        dispense($user, $id, $items, ['client_ref' => post('client_ref'), 'collected_by' => post('collected_by'), 'guardian_name' => post('guardian_name'),
            'label_checked' => post('label_checked') === '1', 'instructions_given' => post('instructions_given') === '1']);
        return [$items ? 'Saved. The patient record and the stock card were updated together.' : 'The shortage was recorded. No stock moved.', $here];
    },
    'close' => function () use ($user, $id, $here) {
        close_prescription($user, $id, post('reason'));
        return ['The prescription was closed.', $here];
    },
    'reverse' => function () use ($user, $here) {
        reverse_movement($user, (int) dispensing_record((int) post('dispensing'))['movement_id'], post('reason'));
        return ['The entry was reversed and the stock was put back on the card.', $here];
    },
    'return' => function () use ($user, $here) {
        patient_return($user, (int) post('dispensing'), post('quantity'), post('reason'));
        return ['The returned medicine was recorded as quarantined. Do not put it back on the shelf.', $here];
    },
]);
$rx = one('SELECT p.*, l.name AS location, u.full_name AS entered FROM prescriptions p JOIN locations l ON l.id = p.location_id JOIN users u ON u.id = p.entered_by WHERE p.id = ?', [$id]);
$lines = prescription_lines($id);
$place = (int) $user['location_id'];
page_start("Prescription {$rx['number']}");
?>
<p><?= badge($rx['status']) ?></p>
<dl class="facts">
    <div><dt>Patient</dt><dd><a href="patient.php?id=<?= $patient['id'] ?>"><?= e($patient['name']) ?></a><br><?= e($patient['number']) ?></dd></div>
    <div><dt>Sex and year of birth</dt><dd><?= $patient['sex'] === 'F' ? 'Female' : 'Male' ?>, <?= e($patient['birth_year']) ?></dd></div>
    <div><dt>Prescriber</dt><dd><?= e($rx['prescriber']) ?><br><?= d($rx['written_on']) ?></dd></div>
    <div><dt>Entered by</dt><dd><?= e($rx['entered']) ?><br><?= e($rx['location']) ?></dd></div>
</dl>
<?php
table(['Medicine' => '', 'Instructions' => '', 'Prescribed' => 'n', 'Given' => 'n', 'Still owed' => 'n'], array_map(fn($l) => [$l['label'], $l['instructions'], $l['quantity'], $l['given'],
    html(($l['owed'] ? '<span class="strong">' : '<span>') . n($l['owed']) . '</span>')], $lines));

if ($rx['status'] === 'OPEN') {
    echo '<h2>Give medicine now, from ' . e($user['location_name']) . '</h2><form method="post" class="box">' . form_token('dispense')
        . '<input type="hidden" name="client_ref" value="' . uuid() . '">';
    $rows = [];
    $any = false;
    foreach ($lines as $l) {
        if (!$l['owed']) {
            continue;
        }
        $pick = fefo($place, (int) $l['medicine_id'], $l['owed']);
        foreach ($pick['plan'] as $p) {
            $any = true;
            $rows[] = [$l['label'], $p['batch']['number'], d($p['batch']['expiry_date']), $p['batch']['balance'],
                html('<strong>' . n($p['quantity']) . '</strong><input type="hidden" name="give[' . $l['id'] . '-' . $p['batch']['id'] . ']" value="' . $p['quantity'] . '">')];
        }
        if ($pick['short']) {
            $rows[] = [$l['label'], html('<span class="strong">Not enough stock</span>'), '', '', html('<span class="strong">' . n($pick['short']) . ' will still be owed</span>')];
        }
    }
    table(['Medicine' => '', 'Batch, earliest expiry first' => '', 'Expires' => '', 'Stock here' => 'n', 'Give now' => 'n'], $rows);
    if ($any) {
        echo '<p><a class="button second" href="label.php?prescription=' . $id . '" target="_blank">Print labels</a> Print and attach the labels before you check the medicine.</p>';
    }
    $ward = $user['location_kind'] === 'WARD';
    echo '<div class="grid">' . choice($any ? 'Collected by' : 'Who was told', 'collected_by', ['PATIENT' => 'Patient', 'GUARDIAN' => 'Parent or guardian', 'WARD' => 'Given on the ward'], $ward ? 'WARD' : '')
        . '<div id="guardian" class="field"><label for="g">Guardian’s name</label><input id="g" name="guardian_name" maxlength="100" value="' . e(old('guardian_name')) . '"></div></div>'
        . '<label class="check"><input type="checkbox" name="label_checked" value="1" required>' . ($any ? 'I checked the patient, medicine, strength, quantity and label' : 'I checked the shelf and there is no usable stock') . '</label>'
        . '<label class="check"><input type="checkbox" name="instructions_given" value="1" required>' . ($any ? 'I gave the instructions' : 'I told the patient or guardian what to do next') . '</label>'
        . '<div class="actions"><button>' . ($any ? 'Confirm and hand over' : 'Record the shortage') . '</button></div></form>'
        . '<details><summary>The balance is no longer needed</summary><form method="post" class="inline">' . form_token('close') . '<label>Reason<input name="reason" required maxlength="250"></label><button class="danger" data-confirm="Close this prescription?">Close prescription</button></form></details>';
}
$given = array_filter(dispensing_register('2000-01-01', '2100-01-01', null, null, (int) $patient['id']), fn($g) => $g['prescription_id'] == $id);
echo '<h2>Medicine given on this prescription</h2>';
table(['Date' => '', 'Medicine' => '', 'Batch' => '', 'Quantity' => 'n', 'Dispensed by' => '', 'Collected by' => '', 'Notes and corrections' => ''], array_map(function ($g) use ($user) {
    $notes = $g['reversed'] ? '<span class="badge bad">Reversed</span> ' : '';
    $notes .= $g['brought_back'] > 0 ? e("{$g['brought_back']} brought back, quarantined. ") : '';
    $notes .= $g['was_offline'] ? 'Entered offline. ' : '';
    if (!$g['reversed']) {
        $notes .= '<a href="label.php?handover=' . $g['handover_id'] . '" target="_blank">Print label again</a>';
        $hidden = '<input type="hidden" name="dispensing" value="' . $g['id'] . '">';
        $notes .= '<details><summary>Patient brought medicine back</summary><form method="post" class="inline">' . form_token('return') . $hidden . '<label>Quantity<input type="number" name="quantity" min="1" max="' . ($g['quantity'] - $g['brought_back'])
            . '" required></label><label>Reason<input name="reason" required maxlength="250"></label><button class="second">Save</button></form></details>';
        if ($user['role'] === 'PHARMACIST') {
            $notes .= '<details><summary>Wrong entry</summary><form method="post" class="inline">' . form_token('reverse') . $hidden . '<label>Reason<input name="reason" required maxlength="250"></label><button class="danger" data-confirm="Reverse this entry?">Reverse</button></form></details>';
        }
    }
    return [dt($g['occurred_at']), $g['label'], $g['batch_number'], $g['quantity'], $g['dispenser'], collector($g), html($notes)];
}, $given), 'Nothing has been given yet.');
page_end();
