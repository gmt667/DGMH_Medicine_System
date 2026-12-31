<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'STORES', 'MANAGER']);
$id = get_int('batch') ?? 0;
if (!val('SELECT id FROM batches WHERE id = ?', [$id])) {
    not_found('batch');
}
handle_post(['block' => function () use ($user, $id) {
    set_batch_blocked($user, $id, true, post('reason'));
    return ['The batch is blocked at every location. Contact the patients listed below if this is a recall.', "trace.php?batch=$id"];
}, 'unblock' => function () use ($user, $id) {
    set_batch_blocked($user, $id, false, post('reason'));
    return ['The batch can be used again.', "trace.php?batch=$id"];
}]);
$batch = batch($id);
$trace = trace_batch($id);
$t = $trace['totals'];
$pharmacist = $user['role'] === 'PHARMACIST';
page_start('Medicine trace', "{$batch['label']}, batch {$batch['number']}, expires " . d($batch['expiry_date']));
if ($batch['status'] === 'BLOCKED') {
    echo '<div class="message bad"><strong>Blocked.</strong> ' . e($batch['block_reason']) . '</div>';
}
echo '<h2>Where did this batch go?</h2>';
table(['Location' => '', 'Received' => 'n', 'Issued' => 'n', 'Returned' => 'n', 'To patients' => 'n', 'Losses' => 'n', 'Count changes' => 'n', 'On hand' => 'n'],
    array_map(fn($p) => [$p['location'], $p['received'], $p['issued'], $p['returned'], $p['dispensed'], $p['losses'], $p['counts'], $p['balance']], $trace['places']));
echo '<h2>Does it add up?</h2>';
table(['Supplied' => 'n', 'On hand' => 'n', 'With patients' => 'n', 'Losses' => 'n', 'Count changes' => 'n', 'In transit' => 'n', 'Delivery difference' => 'n', 'Total explained' => 'n'],
    [[$t['supplied'], $t['on_hand'], $t['dispensed'], $t['losses'], $t['counts'], $t['transit'], $t['review'], $t['accounted']]]);
echo $t['supplied'] === $t['accounted'] ? '<div class="message good">Every unit supplied is accounted for in the records.</div>' : '<div class="message bad">The records differ by ' . n($t['supplied'] - $t['accounted']) . '.</div>';
echo '<h2>Stock movements</h2>';
table(['Date' => '', 'Location' => '', 'Entry' => '', 'Reference' => '', 'Quantity' => 'n', 'By' => ''], array_map(fn($m) => [dt($m['occurred_at']), $m['location'], MOVEMENT_NAMES[$m['kind']] . ($m['reverses_id'] ? ' (reversal)' : ''), $m['reference'], $m['quantity'], $m['full_name']], $trace['timeline']));
echo '<h2>Patients who received this batch: ' . n($trace['people']) . '</h2>';
if ($user['role'] === 'STORES') {
    echo '<p class="note">Your role shows the number of patients only.</p>';
} else {
    if ($pharmacist && $trace['given']) {
        audit($user, 'View patients of batch', $batch['number'], $trace['people'] . ' patients');
    }
    table(['Date' => '', 'Patient' => ''] + ($pharmacist ? ['Name' => ''] : []) + ['Quantity' => 'n', 'Location' => '', 'Dispensed by' => '', 'Collected by' => ''], array_map(fn($g) => [
        dt($g['occurred_at']), $pharmacist && can_dispense($user) ? link_to("patient.php?id={$g['patient_id']}", $g['patient_number']) : $g['patient_number'], ...($pharmacist ? [$g['patient_name']] : []),
        html(n($g['quantity']) . ($g['reversed'] ? ' <span class="badge bad">Reversed</span>' : '')), $g['location'], $g['dispenser'], $g['collected_by'] === 'GUARDIAN' ? 'Guardian' : ($g['collected_by'] === 'WARD' ? 'Ward' : 'Patient'),
    ], $trace['given']), 'No patient has received this batch.');
}
if ($pharmacist) {
    $blocked = $batch['status'] === 'BLOCKED';
    echo '<h2>' . ($blocked ? 'Allow this batch again' : 'Block or recall this batch') . '</h2><form method="post" class="inline">' . form_token($blocked ? 'unblock' : 'block')
        . '<label>Reason<input name="reason" required maxlength="200"></label><button class="danger" data-confirm="Change the state of this batch at every location?">' . ($blocked ? 'Unblock' : 'Block') . '</button></form>';
}
echo '<div class="actions"><button type="button" class="second" data-print>Print</button></div>';
page_end();
