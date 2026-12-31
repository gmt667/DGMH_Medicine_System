<?php
// Invented data for demonstrations and tests. No real patient is included.
// It posts 200 dispensing records for 60 test patients and plants 10 known
// count errors, which the reconciliation report must find.

require_once __DIR__ . '/reports.php';

const DEMO_PASSWORD = 'Demo-dgmh-2026';

function demo_locations(): array
{
    $ids = [];
    foreach ([['STORE', 'DGMH main store', 'STORE'], ['OPD', 'Outpatient dispensary', 'DISPENSARY'], ['MALE', 'Male ward', 'WARD'], ['FEMALE', 'Female ward', 'WARD'],
        ['PAED', 'Paediatric ward', 'WARD'], ['MAT', 'Maternity ward', 'WARD'], ['EYE', 'Ophthalmology department', 'WARD'], ['MLO', 'Mlowe Health Centre', 'FACILITY'],
        ['LUW', 'Luwuchi Health Centre', 'FACILITY'], ['TCH', 'Tchalo Health Centre', 'FACILITY'], ['MSU', 'Msumbe Health Centre', 'FACILITY'], ['ZUN', 'Zunga Health Post', 'FACILITY']] as [$code, $name, $kind]) {
        $ids[$code] = insert('locations', ['code' => $code, 'name' => $name, 'kind' => $kind]);
    }
    return $ids;
}

/** Create users and return them by username. */
function demo_users(array $places, string $password = DEMO_PASSWORD): array
{
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $list = [['pharmacist', 'Pharmacist One', 'PHARMACIST', 'OPD'], ['pharmacist2', 'Pharmacist Two', 'PHARMACIST', 'OPD'], ['stores', 'Stores Officer', 'STORES', 'STORE'],
        ['dispenser', 'OPD Dispenser', 'DISPENSER', 'OPD'], ['manager', 'Hospital Manager', 'MANAGER', null]];
    foreach (['MALE' => 'male', 'FEMALE' => 'female', 'PAED' => 'paediatric', 'MAT' => 'maternity', 'EYE' => 'eye'] as $code => $name) {
        $list[] = ["nurse.$name", ucfirst($name) . ' Nurse', 'NURSE', $code];
    }
    foreach (['MLO' => 'mlowe', 'LUW' => 'luwuchi', 'TCH' => 'tchalo', 'MSU' => 'msumbe', 'ZUN' => 'zunga'] as $code => $name) {
        $list[] = ["receiver.$name", ucfirst($name) . ' Receiver', 'RECEIVER', $code];
        $list[] = ["dispenser.$name", ucfirst($name) . ' Dispenser', 'DISPENSER', $code];
    }
    $users = [];
    foreach ($list as [$username, $name, $role, $place]) {
        $id = insert('users', ['username' => $username, 'full_name' => $name, 'role' => $role, 'location_id' => $place ? $places[$place] : null, 'password_hash' => $hash, 'must_change_password' => 0]);
        $users[$username] = load_user($id);
    }
    return $users;
}

function demo_medicines(): array
{
    $ids = [];
    foreach ([['MED-A', 'Medicine A (worked example)', '', 'tablet', 'tablet', 100], ['PARA', 'Paracetamol', '500 mg', 'tablet', 'tablet', 1200], ['AMOX', 'Amoxicillin', '250 mg', 'capsule', 'capsule', 600],
        ['LA', 'Artemether and lumefantrine', '20/120 mg', 'tablet', 'tablet', 500], ['COTR', 'Cotrimoxazole', '480 mg', 'tablet', 'tablet', 300], ['ORS', 'Oral rehydration salts', '', 'sachet', 'sachet', 100],
        ['FEFOL', 'Ferrous sulfate and folic acid', '200/0.25 mg', 'tablet', 'tablet', 300], ['TEO', 'Tetracycline eye ointment', '1%', 'tube', 'tube', 20]] as [$code, $name, $strength, $form, $unit, $level]) {
        $ids[$code] = insert('medicines', compact('code', 'name', 'strength', 'form', 'unit') + ['reorder_level' => $level]);
    }
    return $ids;
}

/** Request, approve, issue and count one RIV. $counts changes what is counted. */
function demo_transfer(array $users, array $requester, array $lines, string $when, array $counts = []): int
{
    $id = request_medicine($requester, $lines, '', '', $when);
    approve_voucher($users['pharmacist'], $id, [], '', $when);
    issue_voucher($users['stores'], $id, 'Hospital driver', $when);
    $counted = [];
    foreach (voucher_allocations($id) as $part) {
        $counted[$part['id']] = $counts[$part['medicine_id']] ?? $part['issued'];
    }
    receive_voucher($requester, $id, $counted, date('Y-m-d H:i:s', strtotime($when) + 5 * 3600));
    return $id;
}

function demo_dispense(array $user, int $patient, array $lines, string $when, string $collector = 'PATIENT', string $guardian = ''): void
{
    $rx = create_prescription($user, $patient, 'Clinician ' . sprintf('%02d', $patient % 5 + 1), $lines, substr($when, 0, 10), true, $when);
    $items = [];
    foreach (prescription_lines($rx) as $line) {
        foreach (fefo((int) $user['location_id'], (int) $line['medicine_id'], $line['owed'])['plan'] as $p) {
            $items[] = ['line' => $line['id'], 'batch' => $p['batch']['id'], 'quantity' => $p['quantity']];
        }
    }
    dispense($user, $rx, $items, ['client_ref' => uuid(), 'collected_by' => $collector, 'guardian_name' => $guardian, 'label_checked' => 1, 'instructions_given' => 1, 'occurred_at' => $when]);
}

/** Fill an empty database. Returns the planted errors. */
function load_demo(string $password = DEMO_PASSWORD): array
{
    if (val('SELECT COUNT(*) FROM stock_movements') > 0) {
        throw new RuleError('This database already has stock records.');
    }
    return transaction(function () use ($password) {
        mt_srand(2026);
        $at = fn(int $daysAgo, int $hour = 9, int $minute = 0) => date('Y-m-d H:i:s', strtotime("-$daysAgo days $hour:" . sprintf('%02d', $minute)));
        $expiry = fn(int $days) => date('Y-m-d', strtotime("+$days days"));
        $places = demo_locations();
        $users = demo_users($places, $password);
        $med = demo_medicines();
        $store = $users['stores'];

        // Supplier deliveries
        receive_stock($store, $med['MED-A'], 'B-104', $expiry(240), 1000, 'Demo supplier', 'GRN-1001', false, $at(60));
        $supply = ['PARA' => 2100, 'AMOX' => 1200, 'LA' => 900, 'COTR' => 500, 'ORS' => 180, 'FEFOL' => 720, 'TEO' => 30];
        foreach ($supply as $code => $quantity) {
            receive_stock($store, $med[$code], "$code-01", $expiry($code === 'ORS' ? 70 : mt_rand(200, 420)), $quantity, 'Demo supplier', 'GRN-1001', false, $at(60, 10));
            receive_stock($store, $med[$code], "$code-02", $expiry(mt_rand(500, 700)), intdiv($quantity, 3), 'Demo supplier', 'GRN-1014', false, $at(30, 10));
        }

        // One batch followed from the main store to 20 patients (Table 4 of the proposal)
        $patients = [];
        for ($i = 1; $i <= 20; $i++) {
            $patients[$i] = register_patient($users['dispenser.mlowe'], sprintf('Test Patient %02d', $i), $i % 2 ? 'F' : 'M', 1950 + $i * 3, '', null, $at(55));
        }
        demo_transfer($users, $users['receiver.mlowe'], [['medicine' => $med['MED-A'], 'quantity' => 400]], $at(56), [$med['MED-A'] => 380]);
        for ($i = 1; $i <= 20; $i++) {
            demo_dispense($users['dispenser.mlowe'], $patients[$i], [['medicine' => $med['MED-A'], 'quantity' => 15]], $at(50 - intdiv($i, 4), 8 + $i % 8, $i),
                $i % 5 === 0 ? 'GUARDIAN' : 'PATIENT', $i % 5 === 0 ? 'Test Guardian' : '');
        }
        $batchA = (int) val("SELECT id FROM batches WHERE number = 'B-104'");
        decide_adjustment($users['pharmacist'], record_loss($users['receiver.mlowe'], $batchA, 5, 'Damaged by water', $at(20)), true);
        record_count($users['receiver.mlowe'], $batchA, 75, 'Monthly count', $at(10));

        // Transfers to every ward and facility
        $staff = ['OPD' => 'dispenser', 'MALE' => 'nurse.male', 'FEMALE' => 'nurse.female', 'PAED' => 'nurse.paediatric', 'MAT' => 'nurse.maternity', 'EYE' => 'nurse.eye',
            'MLO' => 'dispenser.mlowe', 'LUW' => 'dispenser.luwuchi', 'TCH' => 'dispenser.tchalo', 'MSU' => 'dispenser.msumbe', 'ZUN' => 'dispenser.zunga'];
        $range = ['OPD' => ['PARA' => 300, 'AMOX' => 150, 'LA' => 120, 'COTR' => 110, 'ORS' => 30], 'MALE' => ['PARA' => 120, 'AMOX' => 100, 'COTR' => 90], 'FEMALE' => ['PARA' => 120, 'AMOX' => 180, 'LA' => 90],
            'PAED' => ['PARA' => 100, 'AMOX' => 100, 'ORS' => 30], 'MAT' => ['PARA' => 130, 'FEFOL' => 330], 'EYE' => ['TEO' => 12, 'PARA' => 110], 'MLO' => ['PARA' => 150, 'AMOX' => 110, 'LA' => 100],
            'LUW' => ['PARA' => 130, 'LA' => 110, 'ORS' => 15], 'TCH' => ['PARA' => 120, 'COTR' => 100, 'AMOX' => 100], 'MSU' => ['PARA' => 110, 'LA' => 100, 'FEFOL' => 200], 'ZUN' => ['PARA' => 110, 'ORS' => 20]];
        $day = 58;
        foreach ($range as $code => $items) {
            $username = str_replace('dispenser.', 'receiver.', $staff[$code]);
            demo_transfer($users, $users[$username], array_map(fn($c, $n) => ['medicine' => $med[$c], 'quantity' => $n], array_keys($items), $items), $at($day--, 10));
        }

        // 40 more patients and enough dispensing to reach 200 records
        for ($i = 21; $i <= 60; $i++) {
            $code = array_keys($staff)[$i % 11];
            $patients[$i] = [$code, register_patient($users[$staff[$code]], sprintf('Test Patient %02d', $i), $i % 2 ? 'F' : 'M', $code === 'PAED' ? 2016 + $i % 8 : 1945 + $i, '', null, $at(46))];
        }
        $amount = ['PARA' => [10, 18, 20], 'AMOX' => [15, 21], 'LA' => [6, 12, 24], 'COTR' => [10, 20], 'ORS' => [2, 3], 'FEFOL' => [30], 'TEO' => [1]];
        $records = 20;
        for ($turn = 0; $records < 190; $turn++) {
            if ($turn > 1000) {
                throw new RuleError('The demonstration stock is too small.');
            }
            [$code, $patient] = $patients[21 + $turn % 40];
            $items = array_keys($range[$code]);
            shuffle($items);
            $lines = [];
            foreach (array_slice($items, 0, min(190 - $records, mt_rand(1, 2))) as $c) {
                $quantity = $amount[$c][array_rand($amount[$c])];
                if (usable_stock($places[$code], $med[$c]) >= $quantity) {
                    $lines[] = ['medicine' => $med[$c], 'quantity' => $quantity];
                }
            }
            if ($lines) {
                $child = $code === 'PAED';
                demo_dispense($users[$staff[$code]], $patient, $lines, $at(max(2, 44 - intdiv($turn * 42, 115)), 8 + $turn % 8, $turn % 60), in_array($code, ['MALE', 'FEMALE', 'MAT', 'EYE', 'PAED'], true) ? 'WARD' : ($child ? 'GUARDIAN' : 'PATIENT'));
                $records = (int) val('SELECT COUNT(*) FROM dispensings');
            }
        }

        // Later deliveries. One arrives five tablets short.
        demo_transfer($users, $users['dispenser'], [['medicine' => $med['PARA'], 'quantity' => 100]], $at(1, 8));
        demo_transfer($users, $users['receiver.mlowe'], [['medicine' => $med['AMOX'], 'quantity' => 60]], $at(1, 8, 20));
        demo_transfer($users, $users['receiver.msumbe'], [['medicine' => $med['LA'], 'quantity' => 60]], $at(1, 8, 40), [$med['LA'] => 55]);

        // Counts: 10 are wrong on purpose, the others match
        $wrong = [['OPD', 'PARA', -40], ['OPD', 'AMOX', -25], ['MALE', 'PARA', -12], ['FEMALE', 'AMOX', -30], ['PAED', 'ORS', -4], ['MAT', 'FEFOL', -60], ['MLO', 'LA', -18], ['LUW', 'PARA', 15], ['TCH', 'COTR', -20], ['ZUN', 'ORS', 3]];
        $planted = [];
        foreach ($wrong as [$code, $c, $error]) {
            $batch = (int) val('SELECT id FROM batches WHERE number = ?', ["$c-01"]);
            record_count($users[$staff[$code]], $batch, balance($places[$code], $batch) + $error, 'Monthly count', $at(1, 15));
            $planted[] = ['location_id' => $places[$code], 'medicine_id' => $med[$c], 'unexplained' => -$error];
        }
        foreach ([['OPD', 'LA'], ['EYE', 'TEO'], ['MSU', 'LA'], ['MAT', 'PARA'], ['TCH', 'PARA']] as [$code, $c]) {
            $batch = (int) val('SELECT id FROM batches WHERE number = ?', ["$c-01"]);
            record_count($users[$staff[$code]], $batch, balance($places[$code], $batch), 'Monthly count', $at(1, 15));
        }

        // The last 10 records are from today
        $morning = strtotime('today');
        foreach (['OPD', 'MLO', 'OPD', 'MALE', 'OPD', 'MLO', 'PAED', 'OPD', 'MAT', 'LUW'] as $i => $code) {
            $known = array_values(array_filter(array_slice($patients, 20), fn($p) => $p[0] === $code));
            demo_dispense($users[$staff[$code]], $known[$i % count($known)][1], [['medicine' => $med['PARA'], 'quantity' => 10]], date('Y-m-d H:i:s', max($morning, time() - (10 - $i) * 1500)), in_array($code, ['MALE', 'PAED', 'MAT'], true) ? 'WARD' : 'PATIENT');
        }

        // Patients who could not be served, because the place had no stock
        foreach ([['OPD', 'TEO', 1, 3], ['LUW', 'AMOX', 15, 2], ['MSU', 'ORS', 3, 1]] as [$code, $c, $quantity, $daysAgo]) {
            $known = array_values(array_filter(array_slice($patients, 20), fn($p) => $p[0] === $code));
            demo_dispense($users[$staff[$code]], $known[0][1], [['medicine' => $med[$c], 'quantity' => $quantity]], $at($daysAgo, 11));
        }

        // Work left open so that every screen has something to try
        request_medicine($users['receiver.zunga'], [['medicine' => $med['PARA'], 'quantity' => 300], ['medicine' => $med['ORS'], 'quantity' => 40]], '', 'Running low before the holiday');
        $id = request_medicine($users['receiver.tchalo'], [['medicine' => $med['AMOX'], 'quantity' => 200]], '', '', $at(2));
        approve_voucher($users['pharmacist'], $id, [], '', $at(1));
        $id = request_medicine($users['receiver.luwuchi'], [['medicine' => $med['LA'], 'quantity' => 150]], '', '', $at(8));
        approve_voucher($users['pharmacist'], $id, [], '', $at(7));
        issue_voucher($users['stores'], $id, 'Hospital driver', $at(6));
        record_loss($users['nurse.eye'], (int) val("SELECT id FROM batches WHERE number = 'TEO-01'"), 2, 'Tubes leaked');
        return $planted;
    });
}
