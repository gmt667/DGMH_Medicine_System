<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'STORES', 'DISPENSER', 'NURSE', 'RECEIVER', 'MANAGER']);
$everywhere = sees_everything($user);
$place = $everywhere ? get_int('location') : (int) $user['location_id'];
$start = get_date('start', date('Y-m-01'));
$end = get_date('end', today());
$location = $place ? one('SELECT * FROM locations WHERE id = ?', [$place]) : null;
$types = [
    'reconciliation' => ['Reconciliation', 'Compares stock received with stock dispensed, returned, lost and counted. A positive difference means stock is missing or an entry was not made. The report cannot say why.'],
    'dispensing' => ['Medicines given to patients', 'Quantity and number of patients for each medicine. Reversed entries are left out.'],
    'register' => ['Dispensing register', 'Every handover, with patient number, batch and dispenser. Names are not shown.'],
    'distribution' => ['Distribution on RIVs', 'Quantity issued and received for each voucher.'],
    'consumption' => ['Consumption and reorder', 'Average use over the last ' . CONSUMPTION_DAYS . ' days, without the days when stock was zero. The dates above do not change this report.'],
    'expiry' => ['Expiring stock', 'Stock that has expired or will expire within ' . EXPIRY_WARNING_DAYS . ' days. The dates above do not change this report.'],
    'stockouts' => ['Stock-outs', 'Requests at the counter that could not be filled because usable stock was finished.'],
];
if ($user['role'] === 'STORES' || $user['role'] === 'RECEIVER') {
    unset($types['register']);
}
$type = isset($types[get_text('type')]) ? get_text('type') : 'reconciliation';
switch ($type) {
    case 'reconciliation':
        $columns = ['Location' => '', 'Medicine' => '', 'Opening' => 'n', 'Received' => 'n', 'Issued' => 'n', 'Dispensed' => 'n', 'Returned' => 'n', 'Losses' => 'n', 'On hand' => 'n', 'Unexplained' => 'n', 'Physical count' => ''];
        $data = reconciliation($start, $end, $place);
        // Put rows with a difference first, the largest at the top.
        usort($data, fn($a, $b) => abs($b['unexplained']) <=> abs($a['unexplained']));
        $differences = count(array_filter($data, fn($r) => $r['unexplained'] !== 0));
        $rows = array_map(fn($r) => [$r['location'], $r['label'], $r['opening'], $r['received'], $r['issued'], $r['dispensed'], $r['returned'], $r['losses'], $r['on_hand'],
            $r['unexplained'] ? html('<span class="strong">' . n($r['unexplained']) . '</span>') : 0, $r['count_state'] . ($r['pending'] ? ', waiting for approval' : '')], $data);
        break;
    case 'dispensing':
        $columns = ['Location' => '', 'Medicine' => '', 'Unit' => '', 'Quantity given' => 'n', 'Patients' => 'n'];
        $rows = array_map(fn($r) => [$r['location'], $r['label'], $r['unit'], $r['quantity'], $r['patients']], dispensing_summary($start, $end, $place));
        break;
    case 'register':
        $columns = ['Date' => '', 'Location' => '', 'Patient' => '', 'Prescription' => '', 'Medicine' => '', 'Batch' => '', 'Quantity' => 'n', 'Dispensed by' => '', 'Collected by' => '', 'Notes' => ''];
        $rows = array_map(fn($r) => [dt($r['occurred_at']), $r['location'], $r['patient_number'], $r['prescription_number'], $r['label'], $r['batch_number'], $r['quantity'], $r['dispenser'],
            ['PATIENT' => 'Patient', 'GUARDIAN' => 'Guardian', 'WARD' => 'Ward'][$r['collected_by']], implode(', ', array_filter([$r['reversed'] ? 'Reversed' : '', $r['was_offline'] ? 'Offline' : '']))], dispensing_register($start, $end, $place));
        break;
    case 'distribution':
        $columns = ['Issued on' => '', 'Voucher' => '', 'To' => '', 'Medicine' => '', 'Batch' => '', 'Issued' => 'n', 'Received' => 'n', 'Explained' => 'n', 'Outstanding' => 'n', 'Stage' => ''];
        $rows = array_map(fn($r) => [d($r['issued_at']), link_to("voucher.php?id={$r['voucher_id']}", $r['number']), $r['location'], $r['label'], $r['batch_number'], $r['issued'], $r['received'] ?? '', $r['resolved'], $r['outstanding'], STATUS_NAMES[$r['status']][0]], distribution($start, $end, $place));
        break;
    case 'consumption':
        $columns = ['Medicine' => '', 'Given' => 'n', 'Days in stock' => 'n', 'Average each month' => 'n', 'Usable stock' => 'n', 'Months left' => 'n', 'Suggested order' => 'n', 'State' => ''];
        $rows = array_map(fn($r) => [$r['label'], $r['given'], $r['days'], $r['monthly'] ?? 'Too early', $r['stock'], $r['months'] ?? '', $r['suggested'], $r['low'] ? html('<span class="badge bad">Low</span>') : 'Enough'], consumption($location));
        break;
    case 'expiry':
        $columns = ['Location' => '', 'Medicine' => '', 'Batch' => '', 'Expires' => '', 'Days left' => 'n', 'Quantity' => 'n'];
        $rows = array_map(fn($r) => [$r['location'], $r['label'], $r['number'], d($r['expiry_date']), $r['days_left'], $r['quantity']], expiring($place));
        break;
    default:
        $columns = ['Location' => '', 'Medicine' => '', 'Requests not filled' => 'n', 'Quantity short' => 'n'];
        $rows = array_map(fn($r) => [$r['location'], $r['label'], $r['requests'], $r['quantity']], stockouts($start, $end, $place));
}
if (get_text('format') === 'csv') {
    audit($user, 'Download report', $type, "$start to $end");
    // Plain numbers in the file, not numbers formatted for reading.
    send_csv("{$type}_{$start}_to_{$end}", $columns, array_map(fn($row) => array_map(fn($c) => is_array($c) && preg_match('/^−?[\d,]+$/u', strip_tags($c['html'])) ? str_replace(['−', ','], ['-', ''], strip_tags($c['html'])) : $c, $row), $rows));
}
page_start($types[$type][0], $types[$type][1]);
?>
<form class="inline">
    <label>Report <select name="type"><?= options(array_map(fn($t) => $t[0], $types), $type, null) ?></select></label>
    <?php if ($everywhere): ?><label>Location <select name="location"><?= options(location_options(), $place, 'All locations') ?></select></label><?php endif ?>
    <label>From <input type="date" name="start" value="<?= e($start) ?>"></label><label>To <input type="date" name="end" value="<?= e($end) ?>"></label>
    <button>Show</button><button class="second" name="format" value="csv">Download CSV</button><button type="button" class="second" data-print>Print</button>
</form>
<p><strong><?= e($location['name'] ?? 'All locations') ?></strong><?= in_array($type, ['consumption', 'expiry'], true) ? ', ' . dt(now()) : ', ' . d($start) . ' to ' . d($end) ?></p>
<?php
if ($start > $end) {
    echo '<div class="message bad">The start date is after the end date.</div>';
}
if ($type === 'reconciliation' && $rows) {
    echo $differences ? '<div class="message bad"><strong>' . $differences . ($differences === 1 ? ' difference needs' : ' differences need') . ' an explanation.</strong> They are at the top of the table.</div>'
        : '<div class="message">No difference was found. Rows marked “Not counted” have not been checked against the shelf.</div>';
}
table($columns, $rows, 'No records for this choice.', $types[$type][0]);
page_end();
