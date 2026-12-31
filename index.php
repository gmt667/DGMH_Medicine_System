<?php
// The first page after sign-in. Each role sees its own work and figures.
require __DIR__ . '/includes/dashboard.php';
$user = page_user();
[$days, $start, $end] = dashboard_period();
$place = (int) $user['location_id'];
$titles = ['PHARMACIST' => 'Pharmacy dashboard', 'STORES' => 'Main store dashboard', 'DISPENSER' => 'Dispensing dashboard', 'NURSE' => 'Ward dashboard',
    'RECEIVER' => 'Facility stock dashboard', 'MANAGER' => 'Management dashboard', 'ADMIN' => 'System dashboard'];
page_start($titles[$user['role']], in_array($user['role'], ['PHARMACIST', 'MANAGER', 'ADMIN'], true) ? 'David Gordon Memorial Hospital and linked facilities' : (string) $user['location_name']);
match ($user['role']) {
    'PHARMACIST' => pharmacist_dashboard($user, $days, $start, $end),
    'STORES' => stores_dashboard($user, $days, $start, $end),
    'DISPENSER', 'NURSE' => dispensing_dashboard($user, $place, $days, $start, $end),
    'RECEIVER' => receiver_dashboard($user, $place, $days, $start, $end),
    'MANAGER' => manager_dashboard($days, $start, $end),
    'ADMIN' => admin_dashboard($days, $start, $end),
};
page_end();

/** Patients served now and in the period before, with a sentence that compares them. */
function served_figure(int $days, string $start, string $end, ?int $place = null): array
{
    $before = date('Y-m-d', strtotime("$start -$days days"));
    $params = [];
    $first = val('SELECT MIN(h.occurred_at) FROM handovers h WHERE 1 = 1' . filter('h.location_id', $place, $params), $params);
    $now = patients_served($start, $end, $place);
    return [$now, 'Patients given medicine', change_note($now, patients_served($before, date('Y-m-d', strtotime("$start -1 day")), $place), $first && substr($first, 0, 10) <= $before, $days),
        'reports.php?' . http_build_query(['type' => 'dispensing', 'start' => $start, 'end' => $end]), false];
}

function fill_figure(string $start, string $end, ?int $place = null): array
{
    $fill = first_visit_fill($start, $end, $place);
    return [$fill['total'] ? round($fill['filled'] / $fill['total'] * 100) . '%' : 'None yet', 'Prescriptions filled on the first visit', $fill['total'] ? n($fill['filled']) . ' of ' . n($fill['total']) : 'No prescriptions in this period', '', false];
}

function pharmacist_dashboard(array $user, int $days, string $start, string $end): void
{
    $differences = array_filter(reconciliation($start, $end), fn($r) => $r['unexplained'] !== 0);
    $stock = consumption();
    $expiring = expiring();
    $short = stockouts($start, $end);
    tasks([
        [(int) val("SELECT COUNT(*) FROM vouchers WHERE status = 'REQUESTED' AND requested_by <> ?", [$user['id']]), 'Requests to approve', 'vouchers.php?status=REQUESTED'],
        [(int) val("SELECT COUNT(*) FROM adjustments WHERE status = 'PENDING' AND requested_by <> ?", [$user['id']]), 'Counts and losses to decide', 'counts.php'],
        [(int) val("SELECT COUNT(*) FROM vouchers WHERE status = 'DISCREPANCY'"), 'Delivery differences to explain', 'vouchers.php?status=DISCREPANCY'],
        [(int) val('SELECT COUNT(*) FROM review_items WHERE resolved_at IS NULL'), 'Problems from offline entries', 'reviews.php', true],
        [(int) val("SELECT COUNT(*) FROM vouchers WHERE status = 'TRANSIT' AND issued_at < ?", [date('Y-m-d H:i:s', time() - OVERDUE_DAYS * 86400)]), 'Deliveries not counted after ' . OVERDUE_DAYS . ' days', 'vouchers.php?status=TRANSIT', true],
        [count(array_filter($expiring, fn($r) => $r['days_left'] <= 0)), 'Expired batches still on a shelf', 'reports.php?type=expiry', true],
    ]);
    if (can_dispense($user)) {
        echo '<div class="actions"><a class="button" href="patients.php">Dispense to a patient</a><a class="button second" href="batches.php">Trace or recall a batch</a></div>';
    }
    period_choice($days);
    figures([
        served_figure($days, $start, $end),
        fill_figure($start, $end),
        [count($differences), 'Unexplained differences', 'Medicines where the count did not match', 'reports.php?' . http_build_query(['type' => 'reconciliation', 'start' => $start, 'end' => $end]), $differences !== []],
        [array_sum(array_column($short, 'requests')), 'Requests met by a stock-out', count($short) . ' medicine and location pairs', 'reports.php?' . http_build_query(['type' => 'stockouts', 'start' => $start, 'end' => $end]), $short !== []],
    ]);
    echo '<div class="panels">';
    panel('Patients each day, all locations', fn() => day_chart(patients_by_day($start, $end), 'Patients'));
    panel('Requests waiting for approval', fn() => voucher_table(waiting_vouchers("v.status = 'REQUESTED'"), 'requested_at', 'Requested', 'No request is waiting.'));
    panel('Largest unexplained differences', fn() => difference_bars($differences), 'Units of issue. A difference shows where to look, not why it happened.');
    panel('Months of stock left, all locations together', fn() => stock_cover($stock), 'Shortest first, at the present rate of use.');
    panel('Stock-outs', fn() => table(['Location' => '', 'Medicine' => '', 'Requests' => 'n', 'Quantity short' => 'n'], array_map(fn($s) => [$s['location'], $s['label'], $s['requests'], $s['quantity']], array_slice($short, 0, 8)), 'Every request was met in this period.'));
    panel('Expiring soon', fn() => expiry_table($expiring, true));
    echo '</div>';
}

function stores_dashboard(array $user, int $days, string $start, string $end): void
{
    $store = main_store();
    $id = (int) $store['id'];
    $stock = consumption($store);
    $low = count(array_filter($stock, fn($m) => $m['low']));
    $range = period($start, $end);
    $issued = one("SELECT COUNT(*) AS n, AVG(TIMESTAMPDIFF(HOUR, requested_at, issued_at)) / 24 AS wait FROM vouchers WHERE kind = 'RIV' AND issued_at >= ? AND issued_at < ?", $range);
    $overdue = (int) val("SELECT COUNT(*) FROM vouchers WHERE kind = 'RIV' AND status = 'TRANSIT' AND issued_at < ?", [date('Y-m-d H:i:s', time() - OVERDUE_DAYS * 86400)]);
    tasks([
        [(int) val("SELECT COUNT(*) FROM vouchers WHERE status = 'APPROVED'"), 'Vouchers to pick and issue', 'vouchers.php?status=APPROVED'],
        [(int) val("SELECT COUNT(*) FROM vouchers WHERE kind = 'RETURN' AND status = 'TRANSIT'"), 'Returns to count', 'vouchers.php?status=TRANSIT'],
        [$overdue, 'Deliveries to follow up: not counted after ' . OVERDUE_DAYS . ' days', 'vouchers.php?status=TRANSIT', true],
        [count(array_filter(expiring($id), fn($r) => $r['days_left'] <= 0)), 'Expired batches to take off the shelf', 'reports.php?type=expiry&location=' . $id, true],
    ]);
    echo '<div class="actions"><a class="button" href="receive.php">Receive from supplier</a><a class="button second" href="counts.php">Count stock</a></div>';
    period_choice($days);
    figures([
        [count(array_filter($stock, fn($m) => $m['stock'] > 0)), 'Medicines in the main store', 'With usable stock now', 'stock.php?location=' . $id, false],
        [$low, 'Medicines running low', 'Main store stock against use everywhere', 'reports.php?type=consumption&location=' . $id, $low > 0],
        [$issued['n'], 'Vouchers issued', $issued['n'] ? 'Average ' . n(round((float) $issued['wait'], 1)) . ' days from request to issue' : 'None in this period', 'reports.php?' . http_build_query(['type' => 'distribution', 'start' => $start, 'end' => $end]), false],
        [(int) val("SELECT COUNT(DISTINCT reference) FROM stock_movements WHERE kind = 'RECEIPT' AND reverses_id IS NULL AND occurred_at >= ? AND occurred_at < ?", $range), 'Supplier deliveries received', 'By delivery note number', 'receive.php', false],
    ]);
    echo '<div class="panels">';
    panel('Ready to issue', fn() => voucher_table(waiting_vouchers("v.status = 'APPROVED'"), 'approved_at', 'Approved', 'No approved voucher is waiting.'));
    panel('On the way', fn() => voucher_table(waiting_vouchers("v.status = 'TRANSIT'"), 'issued_at', 'Issued', 'Nothing is in transit.'));
    panel('Months of stock left in the main store', fn() => stock_cover($stock, 8, true), 'Shortest first, against use at every location.');
    panel('Vouchers issued to each location', fn() => bars(array_map(fn($r) => [$r['name'], (int) $r['n'], n($r['n']), false, 'reports.php?' . http_build_query(['type' => 'distribution', 'location' => $r['id'], 'start' => $start, 'end' => $end])],
        all("SELECT l.id, l.name, COUNT(*) AS n FROM vouchers v JOIN locations l ON l.id = v.destination_id WHERE v.kind = 'RIV' AND v.issued_at >= ? AND v.issued_at < ? GROUP BY l.id ORDER BY n DESC, l.name", $range)), 'No voucher was issued in this period.'));
    panel('Expiring soon in the main store', fn() => expiry_table(expiring($id), false));
    panel('Latest deliveries from suppliers', fn() => table(['Date' => '', 'Medicine' => '', 'Batch' => '', 'Quantity' => 'n'], array_map(fn($r) => [d($r['occurred_at']), medicine_label($r), $r['number'], $r['quantity']],
        all("SELECT s.occurred_at, s.quantity, b.number, m.name, m.strength, m.form FROM stock_movements s JOIN batches b ON b.id = s.batch_id JOIN medicines m ON m.id = s.medicine_id
             WHERE s.kind = 'RECEIPT' AND s.reverses_id IS NULL AND NOT EXISTS (SELECT 1 FROM stock_movements r WHERE r.reverses_id = s.id) ORDER BY s.occurred_at DESC, s.id DESC LIMIT 6")), 'No delivery yet.'));
    echo '</div>';
}

function dispensing_dashboard(array $user, int $place, int $days, string $start, string $end): void
{
    $ward = $user['location_kind'] === 'WARD';
    $stock = consumption(one('SELECT * FROM locations WHERE id = ?', [$place]));
    $low = count(array_filter($stock, fn($m) => $m['low']));
    $waiting = [];
    $ready = 0;
    foreach (all("SELECT p.*, t.number AS patient_number, t.name AS patient FROM prescriptions p JOIN patients t ON t.id = p.patient_id WHERE p.status = 'OPEN' AND p.location_id = ? ORDER BY p.id LIMIT 200", [$place]) as $p) {
        $owed = array_filter(prescription_lines((int) $p['id']), fn($l) => $l['owed'] > 0);
        $here = (bool) array_filter($owed, fn($l) => usable_stock($place, (int) $l['medicine_id']) > 0);
        $ready += $here ? 1 : 0;
        $waiting[] = ['here' => $here, 'row' => [link_to("prescription.php?id={$p['id']}", $p['number']), "{$p['patient']}, {$p['patient_number']}", implode('; ', array_map(fn($l) => n($l['owed']) . ' ' . $l['label'], $owed)),
            html($here ? '<span class="badge good">In stock</span>' : '<span class="badge bad">Out of stock</span>')]];
    }
    usort($waiting, fn($a, $b) => $b['here'] <=> $a['here']);
    if (can_dispense($user)) {
        echo '<form method="post" action="patients.php" class="box find">' . form_token('search') . '<label for="find">Find a patient to give medicine</label><div class="inline"><input id="find" name="text" required minlength="2" autocomplete="off" placeholder="Patient number or name"><button>Search</button><a class="button second" href="patients.php">Register a new patient</a></div></form>';
    }
    tasks([
        [$ready, 'Patients owed medicine that is now in stock', 'prescriptions.php'],
        [(int) val("SELECT COUNT(*) FROM vouchers WHERE status = 'TRANSIT' AND destination_id = ?", [$place]), 'Deliveries to count when they arrive', 'vouchers.php?status=TRANSIT'],
        [$low, 'Medicines to request: running low here', 'voucher_new.php'],
        [count(array_filter(expiring($place), fn($r) => $r['days_left'] <= 0)), 'Expired batches to take off the shelf', 'reports.php?type=expiry', true],
    ]);
    $today = patients_served(today(), today(), $place);
    $mine = array_reverse(array_filter(dispensing_register(today(), today(), $place), fn($r) => !$r['reversed']));
    echo '<h2>' . ($ward ? 'Ward figures' : 'Figures') . '</h2>';
    period_choice($days);
    figures([
        [$today, 'Patients given medicine today', count($mine) . ' medicines handed over', '', false],
        served_figure($days, $start, $end, $place),
        fill_figure($start, $end, $place),
        [count($waiting), 'Patients still owed medicine', "$ready can be completed now", 'prescriptions.php', false],
    ]);
    echo '<div class="panels">';
    panel('Patients each day', fn() => day_chart(patients_by_day($start, $end, $place), 'Patients'));
    panel('Still owed medicine', fn() => table(['Prescription' => '', 'Patient' => '', 'Owed' => '', 'Stock' => ''], array_column(array_slice($waiting, 0, 8), 'row'), 'Nobody is waiting for medicine.'));
    panel($ward ? 'Months of ward stock left' : 'Months of stock left here', fn() => stock_cover($stock, 8, true), 'Shortest first, at the present rate of use.');
    panel('Given today', fn() => table(['Time' => '', 'Patient' => '', 'Medicine' => '', 'Quantity' => 'n', 'By' => ''], array_map(fn($r) => [date('H:i', strtotime($r['occurred_at'])), link_to("patient.php?id={$r['patient_id']}", $r['patient_number']), $r['label'], $r['quantity'], $r['dispenser']], array_slice($mine, 0, 8)), 'No medicine has been given today.'));
    panel('Expiring soon here', fn() => expiry_table(expiring($place), false));
    panel('Requests and deliveries', fn() => recent_vouchers($place));
    echo '</div>';
}

function recent_vouchers(int $place): void
{
    table(['Voucher' => '', 'Type' => '', 'Requested' => '', 'Stage' => ''], array_map(fn($v) => [link_to("voucher.php?id={$v['id']}", $v['number']), $v['kind'] === 'RIV' ? 'Request' : 'Return', ago($v['requested_at']), html(badge($v['status']))],
        all('SELECT * FROM vouchers WHERE source_id = ? OR destination_id = ? ORDER BY id DESC LIMIT 6', [$place, $place])), 'No request has been made yet.');
}

function receiver_dashboard(array $user, int $place, int $days, string $start, string $end): void
{
    $stock = consumption(one('SELECT * FROM locations WHERE id = ?', [$place]));
    $low = count(array_filter($stock, fn($m) => $m['low']));
    $parts = distribution($start, $end, $place);
    $counted = array_filter($parts, fn($p) => $p['received'] !== null);
    $wrong = array_filter($counted, fn($p) => $p['received'] != $p['issued']);
    $last = val("SELECT MAX(requested_at) FROM adjustments WHERE kind = 'COUNT' AND status <> 'REJECTED' AND location_id = ?", [$place]);
    tasks([
        [(int) val("SELECT COUNT(*) FROM vouchers WHERE status = 'TRANSIT' AND destination_id = ?", [$place]), 'Deliveries to count when they arrive', 'vouchers.php?status=TRANSIT', (bool) val("SELECT 1 FROM vouchers WHERE status = 'TRANSIT' AND destination_id = ? AND issued_at < ? LIMIT 1", [$place, date('Y-m-d H:i:s', time() - OVERDUE_DAYS * 86400)])],
        [$low, 'Medicines to request: running low here', 'voucher_new.php'],
        [count(array_filter(expiring($place), fn($r) => $r['days_left'] <= 0)), 'Expired batches to take off the shelf', 'reports.php?type=expiry', true],
        [!$last || strtotime($last) < strtotime('-31 days') ? 1 : 0, 'Monthly stock count to do', 'counts.php'],
    ]);
    echo '<div class="actions"><a class="button" href="voucher_new.php">Request medicine</a><a class="button second" href="counts.php">Count stock</a><a class="button second" href="return_new.php">Return medicine to store</a></div>';
    period_choice($days);
    figures([
        [count(array_filter($stock, fn($m) => $m['stock'] > 0)), 'Medicines in stock here', 'With usable stock now', 'stock.php', false],
        [$low, 'Medicines running low', 'Less than the minimum months of stock', 'reports.php?type=consumption', $low > 0],
        [count($wrong), 'Deliveries that did not match', 'Of ' . n(count($counted)) . ' batches counted on arrival', 'reports.php?' . http_build_query(['type' => 'distribution', 'start' => $start, 'end' => $end]), $wrong !== []],
        [ago($last), 'Last stock count', $last ? d($last) : 'No count is recorded', 'counts.php', !$last],
    ]);
    echo '<div class="panels">';
    panel('Deliveries on the way', fn() => voucher_table(waiting_vouchers("v.status = 'TRANSIT' AND v.destination_id = ?", [$place]), 'issued_at', 'Issued', 'No delivery is on the way.'));
    panel('Months of stock left here', fn() => stock_cover($stock, 8, true), 'Shortest first, at the present rate of use.');
    panel('Stock now', fn() => table(['Medicine' => '', 'Batch' => '', 'Expires' => '', 'Quantity' => 'n'], array_map(fn($r) => [$r['label'], $r['number'], d($r['expiry_date']), $r['quantity']], stock_on_hand($place)), 'No stock is recorded here.'));
    panel('Requests and deliveries', fn() => recent_vouchers($place));
    panel('Expiring soon here', fn() => expiry_table(expiring($place), false));
    panel('Issued and counted', fn() => table(['Voucher' => '', 'Medicine' => '', 'Issued' => 'n', 'Counted' => 'n', 'Outstanding' => 'n'], array_map(fn($p) => [link_to("voucher.php?id={$p['voucher_id']}", $p['number']), $p['label'], $p['issued'], $p['received'] ?? 'Not yet', $p['outstanding']],
        array_slice(array_reverse($parts), 0, 8)), 'No delivery in this period.'));
    echo '</div>';
}

function manager_dashboard(int $days, string $start, string $end): void
{
    $differences = array_filter(reconciliation($start, $end), fn($r) => $r['unexplained'] !== 0);
    $short = stockouts($start, $end);
    $parts = array_filter(distribution($start, $end), fn($p) => $p['received'] !== null);
    $right = count(array_filter($parts, fn($p) => $p['received'] == $p['issued']));
    $range = ['start' => $start, 'end' => $end];
    period_choice($days);
    figures([
        served_figure($days, $start, $end),
        fill_figure($start, $end),
        [$parts ? round($right / count($parts) * 100) . '%' : 'None yet', 'Deliveries that arrived complete', $parts ? n($right) . ' of ' . n(count($parts)) . ' batches counted on arrival' : 'No delivery was counted in this period', 'reports.php?' . http_build_query(['type' => 'distribution'] + $range), false],
        [count($differences), 'Unexplained differences', 'Medicines where the count did not match', 'reports.php?' . http_build_query(['type' => 'reconciliation'] + $range), $differences !== []],
        [array_sum(array_column($short, 'requests')), 'Requests met by a stock-out', 'Patients who had to wait or come back', 'reports.php?' . http_build_query(['type' => 'stockouts'] + $range), $short !== []],
    ]);
    echo '<div class="panels">';
    panel('Patients each day, all locations', fn() => day_chart(patients_by_day($start, $end), 'Patients'));
    panel('Patients at each location', fn() => bars(array_map(fn($name, $n) => [$name, $n, n($n)], array_keys($all = patients_by_location($start, $end)), $all), 'No location has been added.'));
    panel('Every location at a glance', fn() => table(['Location' => '', 'Patients' => 'n', 'Low medicines' => 'n', 'Stock-out requests' => 'n', 'Batches expiring' => 'n', 'Differences' => 'n', 'Last stock count' => ''], array_map(fn($l) => [
        link_to('reports.php?' . http_build_query(['type' => 'reconciliation', 'location' => $l['id'], 'start' => $start, 'end' => $end]), $l['name']), $l['patients'] ?? 'Does not dispense', mark($l['low']), mark($l['shortages']), mark($l['expiring']), mark($l['differences']), ago($l['counted']),
    ], location_overview($start, $end, $differences))), 'Select a location to open its reconciliation report.', true);
    panel('Largest unexplained differences', fn() => difference_bars($differences), 'Units of issue. A difference shows where to look, not why it happened.');
    panel('Months of stock left, all locations together', fn() => stock_cover(consumption()), 'Shortest first, at the present rate of use.');
    panel('Stock-outs', fn() => table(['Location' => '', 'Medicine' => '', 'Requests' => 'n', 'Quantity short' => 'n'], array_map(fn($s) => [$s['location'], $s['label'], $s['requests'], $s['quantity']], array_slice($short, 0, 8)), 'Every request was met in this period.'));
    panel('Decisions waiting for staff', function () {
        $late = date('Y-m-d H:i:s', time() - OVERDUE_DAYS * 86400);
        table(['Work' => '', 'Waiting' => 'n', 'Oldest' => ''], array_map(fn($w) => [$w[0], (int) $w[1]['n'], $w[1]['n'] ? ago($w[1]['t']) : ''], [
            ['Requests to approve (pharmacist)', one("SELECT COUNT(*) AS n, MIN(requested_at) AS t FROM vouchers WHERE status = 'REQUESTED'")],
            ['Vouchers to issue (main store)', one("SELECT COUNT(*) AS n, MIN(approved_at) AS t FROM vouchers WHERE status = 'APPROVED'")],
            ['Deliveries not counted after ' . OVERDUE_DAYS . ' days', one("SELECT COUNT(*) AS n, MIN(issued_at) AS t FROM vouchers WHERE status = 'TRANSIT' AND issued_at < ?", [$late])],
            ['Delivery differences to explain (pharmacist)', one("SELECT COUNT(*) AS n, MIN(received_at) AS t FROM vouchers WHERE status = 'DISCREPANCY'")],
            ['Counts and losses to decide (pharmacist)', one("SELECT COUNT(*) AS n, MIN(requested_at) AS t FROM adjustments WHERE status = 'PENDING'")],
            ['Problems from offline entries (pharmacist)', one('SELECT COUNT(*) AS n, MIN(created_at) AS t FROM review_items WHERE resolved_at IS NULL')],
        ]));
    });
    echo '</div><div class="actions"><button type="button" class="second" data-print>Print</button></div>';
}

/** Show a number that needs attention in bold. */
function mark(int $number): array
{
    return html($number ? '<span class="strong">' . n($number) . '</span>' : '0');
}

function admin_dashboard(int $days, string $start, string $end): void
{
    $backup = val("SELECT MAX(created_at) FROM audit_log WHERE action = 'Make backup'");
    $old = !$backup || strtotime($backup) < time() - 2 * 86400;
    $range = period($start, $end);
    $https = is_https();
    $locks = (int) val("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()");
    $empty = array_column(all('SELECT l.name FROM locations l WHERE l.is_active = 1 AND NOT EXISTS (SELECT 1 FROM users u WHERE u.location_id = l.id AND u.is_active = 1) ORDER BY l.name'), 'name');
    $demo = (int) val("SELECT COUNT(*) FROM batches WHERE supplier = 'Demo supplier'");
    $locked = (int) val('SELECT COUNT(*) FROM users WHERE locked_until > ?', [now()]);
    $failed = (int) val("SELECT COUNT(*) FROM audit_log WHERE action = 'Failed sign-in' AND created_at >= ? AND created_at < ?", $range);
    tasks([
        [$old ? 1 : 0, 'Backup to make: ' . ($backup ? 'the last one was ' . lcfirst(ago($backup)) : 'none has been made'), 'backup.php', true],
        [$locked, 'Accounts locked after wrong passwords', 'users.php'],
        [count($empty), 'Locations without an active user', 'users.php'],
    ]);
    echo '<div class="actions"><a class="button" href="users.php">Add or change a user</a><a class="button second" href="backup.php">Make a backup</a><a class="button second" href="audit.php">Activity log</a></div>';
    period_choice($days);
    figures([
        [(int) val('SELECT COUNT(*) FROM users WHERE is_active = 1'), 'Active users', (int) val('SELECT COUNT(*) FROM users WHERE is_active = 1 AND must_change_password = 1') . ' must still choose a password', 'users.php', false],
        [(int) val("SELECT COUNT(DISTINCT user_id) FROM audit_log WHERE action = 'Sign in' AND created_at >= ? AND created_at < ?", $range), 'People who signed in', "In the last $days days", '', false],
        [$failed, 'Failed sign-ins', "In the last $days days", 'audit.php?' . http_build_query(['action' => 'Failed sign-in', 'start' => $start, 'end' => $end]), $failed >= 20],
        [ago($backup), 'Last backup', $backup ? dt($backup) : 'Make one today', 'backup.php', $old],
        [n(round((float) val('SELECT SUM(data_length + index_length) / 1048576 FROM information_schema.tables WHERE table_schema = DATABASE()'), 1)) . ' MB', 'Database size', n(val('SELECT COUNT(*) FROM stock_movements')) . ' stock movements', '', false],
    ]);
    echo '<div class="panels">';
    panel('Sign-ins each day', fn() => day_chart(fill_days(array_column(all("SELECT DATE(created_at) AS day, COUNT(*) AS n FROM audit_log WHERE action = 'Sign in' AND created_at >= ? AND created_at < ? GROUP BY day", $range), 'n', 'day'), $start, $end), 'Sign-ins'));
    panel('Safety checks', fn() => table(['Check' => '', 'Result' => '', 'What to do' => ''], array_map(fn($c) => [$c[0], html($c[1] ? '<span class="badge good">Good</span>' : '<span class="badge bad">Not ready</span>'), $c[1] ? '' : $c[2]], [
        ['Secure connection (HTTPS)', $https, 'Install a certificate before real use.'],
        ['Database account has a password', DB_PASS !== '' && DB_USER !== 'root', 'Create a MySQL user and enter it in config.local.php.'],
        ['The database protects posted records', $locks >= 8, 'This server does not allow triggers. The program still refuses changes, but the database does not.'],
        ['No demonstration data', !$demo, 'Use a new, empty database for real work.'],
        ['Backup in the last 2 days', !$old, 'Make a backup and schedule a daily one.'],
        ['Two or more pharmacists', (int) val("SELECT COUNT(*) FROM users WHERE role = 'PHARMACIST' AND is_active = 1") >= 2, 'One pharmacist cannot approve their own entries.'],
    ])));
    panel('Active users by role', fn() => bars(array_map(fn($r) => [ROLE_NAMES[$r['role']], (int) $r['n'], n($r['n'])], all('SELECT role, COUNT(*) AS n FROM users WHERE is_active = 1 GROUP BY role ORDER BY n DESC, role')), 'No users.'));
    panel('Users who have not signed in for 30 days', fn() => table(['User' => '', 'Role' => '', 'Last sign-in' => ''], array_map(fn($u) => [link_to("users.php?id={$u['id']}", $u['full_name']), ROLE_NAMES[$u['role']], ago($u['last'])],
        all("SELECT u.id, u.full_name, u.role, MAX(a.created_at) AS last FROM users u LEFT JOIN audit_log a ON a.user_id = u.id AND a.action = 'Sign in' WHERE u.is_active = 1
             GROUP BY u.id HAVING last IS NULL OR last < ? ORDER BY last, u.full_name LIMIT 8", [date('Y-m-d H:i:s', strtotime('-30 days'))])), 'Everyone has signed in.'), 'Clear “Active” for people who have left.');
    if ($empty) {
        panel('Locations without an active user', fn() => table(['Location' => ''], array_map(fn($name) => [$name], $empty)));
    }
    panel('Latest account and security activity', fn() => table(['Time' => '', 'User' => '', 'Action' => '', 'Record' => ''], array_map(fn($a) => [dt($a['created_at']), $a['full_name'] ?? 'System', $a['action'], $a['target']],
        all("SELECT a.*, u.full_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.action IN ('Failed sign-in', 'Account locked', 'Save user', 'Save location', 'Change password', 'Make backup', 'Download report') ORDER BY a.id DESC LIMIT 8")), 'No activity yet.'));
    echo '</div>';
}
