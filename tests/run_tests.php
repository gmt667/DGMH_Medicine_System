<?php
// Automatic tests. Run:  php tests/run_tests.php
// They use a separate database (dgmh_test), which is deleted and made again.
// Your real database is not touched.

if (PHP_SAPI !== 'cli') {
    exit;
}
// Set first, so no settings file can point the tests at a real database.
define('DB_NAME', 'dgmh_test');
putenv('DGMH_DB_NAME=dgmh_test');
require __DIR__ . '/../includes/demo.php';
require __DIR__ . '/../includes/backup.php';

$passed = 0;
$failed = [];
$group = '';

function group(string $name): void
{
    global $group;
    $group = $name;
    echo "\n$name\n";
}

/** Each test runs in a transaction that is undone, so tests cannot affect each other. */
function test(string $name, callable $work, bool $undo = true): void
{
    global $passed, $failed, $group;
    if ($undo) {
        db()->beginTransaction();
    }
    try {
        $work();
        $passed++;
        echo "  pass  $name\n";
    } catch (Throwable $error) {
        $failed[] = "$group: $name";
        echo "  FAIL  $name\n        " . get_class($error) . ': ' . $error->getMessage() . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ")\n";
    }
    if ($undo && db()->inTransaction()) {
        db()->rollBack();
    }
}

function same($expected, $actual, string $what = 'value'): void
{
    if ($expected != $actual) {
        throw new Exception("$what should be " . json_encode($expected) . ' but was ' . json_encode($actual));
    }
}

/** The action must be refused, and the message must contain the given words. */
function refused(string $words, callable $work): void
{
    try {
        $work();
    } catch (RuleError $error) {
        if (stripos($error->getMessage(), $words) === false) {
            throw new Exception("Wrong message: {$error->getMessage()}");
        }
        return;
    }
    throw new Exception("This should have been refused ($words)");
}

function database_refuses(callable $work): void
{
    try {
        $work();
    } catch (PDOException $error) {
        same('45000', $error->getCode(), 'database error');
        return;
    }
    throw new Exception('The database should have refused this');
}

// ------------------------------------------------------------------- set-up

$server = connect(false);
$server->exec('DROP DATABASE IF EXISTS dgmh_test');
$server->exec('CREATE DATABASE dgmh_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
if (val('SELECT DATABASE()') !== 'dgmh_test') {
    exit("Stopped: the tests are not connected to dgmh_test.\n");
}
run_sql_file(db(), __DIR__ . '/../sql/schema.sql');
$places = demo_locations();
$u = demo_users($places);
$med = demo_medicines();
$admin = load_user(insert('users', ['username' => 'admin', 'full_name' => 'Admin', 'role' => 'ADMIN', 'password_hash' => password_hash(DEMO_PASSWORD, PASSWORD_DEFAULT), 'must_change_password' => 0]));

function days(int $n): string
{
    return date('Y-m-d', strtotime("+$n days"));
}

/** Put stock in the main store. Returns the batch id. */
function supply(string $code, int $quantity, string $batch = 'T-1', int $expires = 300): int
{
    global $u, $med;
    receive_stock($u['stores'], $med[$code], $batch, days($expires), $quantity, 'Supplier', "GRN-$batch-$code");
    return (int) val('SELECT id FROM batches WHERE medicine_id = ? AND number = ?', [$med[$code], strtoupper($batch)]);
}

/** Send stock to a place and count it. */
function send(string $username, string $code, int $quantity, ?int $counted = null): int
{
    global $u, $med;
    return demo_transfer($u, $u[$username], [['medicine' => $med[$code], 'quantity' => $quantity]], now(), $counted === null ? [] : [$med[$code] => $counted]);
}

function patient(string $username = 'dispenser'): int
{
    global $u;
    return register_patient($u[$username], 'Test Person', 'F', 1990);
}

function prescribe(int $patient, string $code, int $quantity, string $username = 'dispenser'): int
{
    global $u, $med;
    return create_prescription($u[$username], $patient, 'Clinician', [['medicine' => $med[$code], 'quantity' => $quantity]], null, true);
}

/** Give everything that is owed and available, as the screen does. */
function give(int $rx, string $username = 'dispenser', array $change = []): array
{
    global $u;
    $items = [];
    foreach (prescription_lines($rx) as $line) {
        foreach (fefo((int) $u[$username]['location_id'], (int) $line['medicine_id'], $line['owed'])['plan'] as $p) {
            $items[] = ['line' => $line['id'], 'batch' => $p['batch']['id'], 'quantity' => $p['quantity']];
        }
    }
    return dispense($u[$username], $rx, $change['items'] ?? $items, $change + ['client_ref' => uuid(), 'collected_by' => 'PATIENT', 'label_checked' => 1, 'instructions_given' => 1]);
}

function offline_entry(array $change = []): array
{
    global $u, $med;
    return $change + ['ref' => uuid(), 'user' => 'dispenser', 'location' => $u['dispenser']['location_id'], 'captured_at' => date('c', time() - 3600),
        'patient' => ['ref' => uuid(), 'name' => 'Offline Person', 'sex' => 'M', 'birth_year' => 1980], 'prescription' => null, 'prescriber' => 'Clinician',
        'items' => [['medicine' => $med['PARA'], 'prescribed' => 20, 'batches' => [['batch' => (int) val("SELECT id FROM batches WHERE number = 'T-1'"), 'quantity' => 20]]]],
        'collected_by' => 'PATIENT', 'label_checked' => true, 'instructions_given' => true];
}

// ------------------------------------------------------ stock and vouchers

group('Stock and vouchers');

test('A supplier receipt adds stock with batch, user and reference', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    same(1000, balance($places['STORE'], $b));
    $m = one('SELECT * FROM stock_movements');
    same([$u['stores']['id'], 'GRN-T-1-PARA', 'RECEIPT'], [$m['user_id'], $m['reference'], $m['kind']]);
});
test('The same delivery reference cannot be entered twice', function () {
    supply('PARA', 1000);
    refused('already been recorded', fn() => supply('PARA', 1000));
});
test('Expired stock cannot be received', fn() => refused('already expired', fn() => supply('PARA', 10, 'OLD', 0)));
test('A batch cannot have two expiry dates', function () use ($u, $med) {
    supply('PARA', 10);
    refused('Check the label', fn() => receive_stock($u['stores'], $med['PARA'], 't-1', days(10), 5, 'S', 'GRN-9'));
});
test('Quantities must be whole numbers above zero', function () use ($u, $med) {
    foreach (['0', '-5', '1.5', 'ten', ''] as $bad) {
        refused('Quantity', fn() => receive_stock($u['stores'], $med['PARA'], 'X', days(9), $bad, 'S', 'R'));
    }
});
foreach (['MLO' => 'receiver.mlowe', 'LUW' => 'receiver.luwuchi', 'TCH' => 'receiver.tchalo', 'MSU' => 'receiver.msumbe', 'ZUN' => 'receiver.zunga'] as $code => $name) {
    test("A complete transfer to $code moves stock once", function () use ($places, $code, $name) {
        $b = supply('PARA', 1000);
        same('RECEIVED', val('SELECT status FROM vouchers WHERE id = ?', [send($name, 'PARA', 300)]));
        same([700, 300], [balance($places['STORE'], $b), balance($places[$code], $b)]);
    });
}
test('Medicine in transit is in neither balance', function () use ($places, $u, $med) {
    $b = supply('PARA', 1000);
    $id = request_medicine($u['dispenser'], [['medicine' => $med['PARA'], 'quantity' => 400]]);
    approve_voucher($u['pharmacist'], $id);
    issue_voucher($u['stores'], $id);
    same([600, 0], [balance($places['STORE'], $b), balance($places['OPD'], $b)]);
    same(400, trace_batch($b)['totals']['transit']);
});
test('400 issued and 380 counted credits 380 and leaves 20 outstanding', function () use ($places) {
    $b = supply('PARA', 1000);
    $id = send('receiver.mlowe', 'PARA', 400, 380);
    same(380, balance($places['MLO'], $b));
    same(['DISCREPANCY', 20], [val('SELECT status FROM vouchers WHERE id = ?', [$id]), voucher_allocations($id)[0]['outstanding']]);
});
test('A difference is closed only when all of it is explained', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    $id = send('receiver.mlowe', 'PARA', 400, 380);
    $part = (int) voucher_allocations($id)[0]['id'];
    resolve_discrepancy($u['pharmacist'], $part, 'FOUND', 15, 'Found in the vehicle');
    same(['DISCREPANCY', 395], [val('SELECT status FROM vouchers WHERE id = ?', [$id]), balance($places['MLO'], $b)]);
    refused('Only 5', fn() => resolve_discrepancy($u['pharmacist'], $part, 'LOST', 6, 'x'));
    resolve_discrepancy($u['pharmacist'], $part, 'LOST', 5, 'Report filed');
    $t = trace_batch($b)['totals'];
    same(['CLOSED', 5, 1000], [val('SELECT status FROM vouchers WHERE id = ?', [$id]), $t['losses'], $t['accounted']]);
});
test('An excess count is flagged and can be corrected at the store', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    $id = send('receiver.mlowe', 'PARA', 400, 410);
    $part = voucher_allocations($id)[0];
    same(-10, $part['outstanding']);
    refused('does not fit', fn() => resolve_discrepancy($u['pharmacist'], (int) $part['id'], 'LOST', 10, 'x'));
    resolve_discrepancy($u['pharmacist'], (int) $part['id'], 'UNDER_ISSUED', 10, 'Store counted again');
    same([590, 410, 'CLOSED'], [balance($places['STORE'], $b), balance($places['MLO'], $b), val('SELECT status FROM vouchers WHERE id = ?', [$id])]);
});
test('Issue takes the batch that expires first and splits when needed', function () use ($places) {
    $late = supply('PARA', 500, 'LATE', 400);
    $early = supply('PARA', 100, 'EARLY', 60);
    send('dispenser', 'PARA', 150);
    same([0, 450], [balance($places['STORE'], $early), balance($places['STORE'], $late)]);
});
test('A blocked batch is never issued', function () use ($places, $u) {
    $bad = supply('PARA', 500, 'BAD', 60);
    $good = supply('PARA', 500, 'GOOD', 400);
    set_batch_blocked($u['pharmacist'], $bad, true, 'Recall');
    send('dispenser', 'PARA', 100);
    same([500, 400], [balance($places['STORE'], $bad), balance($places['STORE'], $good)]);
});
test('A voucher cannot be issued or received twice', function () use ($u) {
    supply('PARA', 1000);
    $id = send('dispenser', 'PARA', 100);
    refused('another stage', fn() => issue_voucher($u['stores'], $id));
    refused('another stage', fn() => receive_voucher($u['dispenser'], $id, []));
});
test('Approval cannot be above the request, and rejection needs a reason', function () use ($u, $med) {
    $id = request_medicine($u['dispenser'], [['medicine' => $med['PARA'], 'quantity' => 50]]);
    $line = voucher_lines($id)[0]['id'];
    refused('above the request', fn() => approve_voucher($u['pharmacist'], $id, [$line => 51]));
    refused('Reason', fn() => reject_voucher($u['pharmacist'], $id, ' '));
});
test('A return to the store must be counted before it is added', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $id = return_to_store($u['dispenser'], $b, 30, 'Not needed');
    same([900, 70], [balance($places['STORE'], $b), balance($places['OPD'], $b)]);
    receive_voucher($u['stores'], $id, [voucher_allocations($id)[0]['id'] => 30]);
    same(930, balance($places['STORE'], $b));
});
test('A wrong receipt is reversed, and both entries stay on the card', function () use ($places, $u, $med) {
    $b = supply('PARA', 1000);
    $m = (int) val('SELECT id FROM stock_movements');
    reverse_movement($u['pharmacist'], $m, 'Typing error');
    same(0, balance($places['STORE'], $b));
    same(2, count(stock_card($places['STORE'], $med['PARA'], today(), today())['rows']));
    refused('already been reversed', fn() => reverse_movement($u['pharmacist'], $m, 'Again'));
});
test('A count changes stock only after another person approves it', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    $id = record_count($u['stores'], $b, 990);
    same(1000, balance($places['STORE'], $b));
    refused('waiting for approval', fn() => record_count($u['stores'], $b, 991));
    decide_adjustment($u['pharmacist'], $id, true);
    same(990, balance($places['STORE'], $b));
});

test('A request can be withdrawn only by its maker, and only before a decision', function () use ($u, $med) {
    $id = request_medicine($u['dispenser'], [['medicine' => $med['PARA'], 'quantity' => 50]]);
    refused('Only the person', fn() => withdraw_request($u['receiver.mlowe'], $id, 'x'));
    withdraw_request($u['dispenser'], $id, 'Wrong medicine');
    same('REJECTED', val('SELECT status FROM vouchers WHERE id = ?', [$id]));
    refused('another stage', fn() => approve_voucher($u['pharmacist'], $id));
    $id = request_medicine($u['dispenser'], [['medicine' => $med['PARA'], 'quantity' => 50]]);
    approve_voucher($u['pharmacist'], $id);
    refused('another stage', fn() => withdraw_request($u['dispenser'], $id, 'x'));
});

// ------------------------------------------------------ patient dispensing

group('Dispensing to patients');

test('Dispensing saves patient, batch, user and time, and reduces stock', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $p = patient();
    $rx = prescribe($p, 'PARA', 20);
    give($rx);
    same(80, balance($places['OPD'], $b));
    $r = dispensing_register(today(), today())[0];
    same([$p, $b, 20, $u['dispenser']['full_name']], [$r['patient_id'], $r['batch_id'], $r['quantity'], $r['dispenser']]);
    same('COMPLETE', val('SELECT status FROM prescriptions WHERE id = ?', [$rx]));
});
test('Every dispensing record has exactly one matching stock movement', function () {
    supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    give(prescribe(patient(), 'PARA', 20));
    same(0, val('SELECT COUNT(*) FROM dispensings d WHERE d.quantity <> (SELECT -SUM(s.quantity) FROM stock_movements s WHERE s.dispensing_id = d.id AND s.batch_id = d.batch_id AND s.reverses_id IS NULL)'));
});
test('A part supply keeps the balance owed and records the shortage', function () use ($u) {
    supply('AMOX', 1000);
    send('dispenser', 'AMOX', 12);
    $rx = prescribe(patient(), 'AMOX', 20);
    give($rx);
    same([12, 8], [prescription_lines($rx)[0]['given'], prescription_lines($rx)[0]['owed']]);
    same(8, val('SELECT quantity FROM unmet_requests'));
    send('dispenser', 'AMOX', 50);
    give($rx);
    same([0, 'COMPLETE'], [prescription_lines($rx)[0]['owed'], val('SELECT status FROM prescriptions WHERE id = ?', [$rx])]);
});
test('When nothing is in stock, no stock moves and the request is counted', function () {
    give(prescribe(patient(), 'ORS', 5));
    same(0, val('SELECT COUNT(*) FROM stock_movements'));
    same([1, 5], [stockouts(today(), today())[0]['requests'], stockouts(today(), today())[0]['quantity']]);
});
test('A completed prescription cannot be given again', function () {
    supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $rx = prescribe(patient(), 'PARA', 20);
    give($rx);
    refused('already been given', fn() => give($rx));
});
test('More than the amount owed is refused', function () {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $rx = prescribe(patient(), 'PARA', 20);
    refused('still owed', fn() => give($rx, 'dispenser', ['items' => [['line' => prescription_lines($rx)[0]['id'], 'batch' => $b, 'quantity' => 21]]]));
});
test('The same prescription entered again gives a warning', function () use ($u, $med) {
    $p = patient();
    prescribe($p, 'PARA', 20);
    refused('already on RX', fn() => create_prescription($u['dispenser'], $p, 'Clinician', [['medicine' => $med['PARA'], 'quantity' => 20]]));
});
test('The check of label and instructions is required', function () {
    supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $rx = prescribe(patient(), 'PARA', 20);
    refused('Check the label', fn() => give($rx, 'dispenser', ['label_checked' => 0]));
    same(0, val('SELECT COUNT(*) FROM dispensings'));
});
test('A guardian must be named', function () {
    supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $rx = prescribe(patient(), 'PARA', 20);
    refused('Guardian', fn() => give($rx, 'dispenser', ['collected_by' => 'GUARDIAN']));
    give($rx, 'dispenser', ['collected_by' => 'GUARDIAN', 'guardian_name' => 'Mother']);
    same('Mother', val('SELECT guardian_name FROM handovers'));
});
test('A ward gives medicine from its own stock', function () use ($places) {
    $b = supply('PARA', 1000);
    send('nurse.male', 'PARA', 100);
    give(prescribe(patient('nurse.male'), 'PARA', 6, 'nurse.male'), 'nurse.male', ['collected_by' => 'WARD']);
    same([94, 900], [balance($places['MALE'], $b), balance($places['STORE'], $b)]);
});
test('A wrong entry is reversed: stock and the amount owed go back', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $rx = prescribe(patient(), 'PARA', 20);
    give($rx);
    $m = (int) val("SELECT id FROM stock_movements WHERE kind = 'DISPENSE'");
    refused('role', fn() => reverse_movement($u['dispenser'], $m, 'x'));
    reverse_movement($u['pharmacist'], $m, 'Wrong patient');
    same([100, 20, 'OPEN'], [balance($places['OPD'], $b), prescription_lines($rx)[0]['owed'], val('SELECT status FROM prescriptions WHERE id = ?', [$rx])]);
});
test('Medicine brought back is quarantined, not added to stock', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    give(prescribe(patient(), 'PARA', 20));
    $d = (int) val('SELECT id FROM dispensings');
    patient_return($u['dispenser'], $d, 5, 'Side effects');
    same(80, balance($places['OPD'], $b));
    refused('more than was given', fn() => patient_return($u['dispenser'], $d, 16, 'x'));
});
test('An expired or blocked batch cannot be given', function () use ($u) {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $rx = prescribe(patient(), 'PARA', 20);
    $items = [['line' => prescription_lines($rx)[0]['id'], 'batch' => $b, 'quantity' => 20]];
    set_batch_blocked($u['pharmacist'], $b, true, 'Recall');
    refused('expired or blocked', fn() => give($rx, 'dispenser', ['items' => $items]));
    set_batch_blocked($u['pharmacist'], $b, false, 'Cleared');
    q('UPDATE batches SET expiry_date = ? WHERE id = ?', [today(), $b]);
    refused('expired or blocked', fn() => give($rx, 'dispenser', ['items' => $items]));
});
test('A failure in the middle of dispensing saves nothing', function () use ($places) {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $rx = prescribe(patient(), 'PARA', 20);
    $line = prescription_lines($rx)[0]['id'];
    refused('batch', fn() => give($rx, 'dispenser', ['items' => [['line' => $line, 'batch' => $b, 'quantity' => 10], ['line' => $line, 'batch' => 999999, 'quantity' => 10]]]));
    same([100, 0, 0], [balance($places['OPD'], $b), val('SELECT COUNT(*) FROM handovers'), val('SELECT COUNT(*) FROM dispensings')]);
});

test('A patient’s details can be corrected, and the log does not show the name', function () use ($u) {
    $p = patient();
    correct_patient($u['dispenser'], $p, 'Right  Name', 'M', 1991, 'Spelling');
    same(['Right Name', 'M', 1991], array_values(one('SELECT name, sex, birth_year FROM patients WHERE id = ?', [$p])));
    same('Changed: name, sex, birth year', val("SELECT detail FROM audit_log WHERE action = 'Correct patient'"));
    refused('Nothing was changed', fn() => correct_patient($u['dispenser'], $p, 'Right Name', 'M', 1991, 'x'));
    refused('Only the location', fn() => correct_patient($u['dispenser.mlowe'], $p, 'Other', 'M', 1991, 'x'));
    refused('future', fn() => correct_patient($u['pharmacist'], $p, 'Other', 'M', 2999, 'x'));
    refused('dispensing', fn() => correct_patient($u['manager'], $p, 'Other', 'M', 1991, 'x'));
});

// ------------------------------------------------ access, privacy, offline

group('Access, privacy and offline work');

test('A person cannot approve their own request', function () use ($u, $med) {
    $id = request_medicine($u['pharmacist'], [['medicine' => $med['PARA'], 'quantity' => 5]]);
    refused('own request', fn() => approve_voucher($u['pharmacist'], $id));
    approve_voucher($u['pharmacist2'], $id);
});
test('A person cannot approve their own count or loss', function () use ($u) {
    $b = supply('PARA', 100);
    send('dispenser', 'PARA', 50);
    $id = record_count($u['pharmacist'], $b, 45);
    refused('own count', fn() => decide_adjustment($u['pharmacist'], $id, true));
});
test('Roles cannot do the work of other roles', function () use ($u, $med, $admin) {
    supply('PARA', 100);
    refused('role', fn() => receive_stock($u['dispenser'], $med['PARA'], 'Z', days(9), 1, 'S', 'R'));
    refused('role', fn() => receive_stock($admin, $med['PARA'], 'Z', days(9), 1, 'S', 'R'));
    refused('dispensing', fn() => register_patient($u['stores'], 'A', 'F', 1990));
    refused('dispensing', fn() => register_patient($u['manager'], 'A', 'F', 1990));
    refused('dispensing', fn() => register_patient($u['receiver.mlowe'], 'A', 'F', 1990));
    refused('role', fn() => save_medicine($u['dispenser'], null, []));
    refused('role', fn() => save_user($u['pharmacist'], null, []));
});
test('Staff cannot receive or return stock for another location', function () use ($u, $med) {
    $b = supply('PARA', 100);
    $id = request_medicine($u['receiver.mlowe'], [['medicine' => $med['PARA'], 'quantity' => 50]]);
    approve_voucher($u['pharmacist'], $id);
    issue_voucher($u['stores'], $id);
    refused('own location', fn() => receive_voucher($u['receiver.zunga'], $id, [voucher_allocations($id)[0]['id'] => 50]));
    refused('more than the balance', fn() => return_to_store($u['receiver.zunga'], $b, 1, 'x'));
});
test('The database refuses to change or delete posted records', function () {
    supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    give(prescribe(patient(), 'PARA', 20));
    database_refuses(fn() => q('UPDATE stock_movements SET quantity = 1'));
    database_refuses(fn() => q('DELETE FROM stock_movements'));
    database_refuses(fn() => q('UPDATE dispensings SET quantity = 1'));
    database_refuses(fn() => q('DELETE FROM audit_log'));
});
test('Five wrong passwords lock the account', function () {
    for ($i = 0; $i < 5; $i++) {
        same(null, check_login('dispenser', 'wrong'));
    }
    refused('Too many', fn() => check_login('dispenser', DEMO_PASSWORD));
    same('stores', check_login('stores', DEMO_PASSWORD)['username']);
});
test('Weak passwords are refused', function () use ($admin) {
    $form = ['username' => 'newuser', 'full_name' => 'New', 'role' => 'MANAGER', 'is_active' => 1];
    foreach (['short', '1234567890', 'newuser-1234', 'aaaaaaaaaaaa'] as $bad) {
        refused('password', fn() => save_user($admin, null, $form + ['password' => $bad]));
    }
    save_user($admin, null, $form + ['password' => 'green-river-41']);
});
test('An offline entry saves the patient, prescription and stock together', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $entry = offline_entry();
    same(true, post_offline_entry($u['dispenser'], $entry)['created']);
    same([80, 1, 1], [balance($places['OPD'], $b), val('SELECT COUNT(*) FROM patients'), val('SELECT was_offline FROM handovers')]);
    same(date('Y-m-d H:i:s', strtotime($entry['captured_at'])), val('SELECT occurred_at FROM handovers'), 'time given');
});
test('Sending an offline entry again does not reduce stock twice', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $entry = offline_entry();
    post_offline_entry($u['dispenser'], $entry);
    same(false, post_offline_entry($u['dispenser'], $entry)['created']);
    same([80, 1, 1], [balance($places['OPD'], $b), val('SELECT COUNT(*) FROM handovers'), val('SELECT COUNT(*) FROM patients')]);
});
test('Two devices that use the same last stock are both kept and flagged', function () use ($places, $u) {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 25);
    post_offline_entry($u['dispenser'], offline_entry());
    post_offline_entry($u['dispenser'], offline_entry());
    same([-15, 'NEGATIVE'], [balance($places['OPD'], $b), val('SELECT kind FROM review_items')]);
    $review = (int) val('SELECT id FROM review_items');
    refused('below zero', fn() => resolve_review($u['pharmacist'], $review, 'x'));
    decide_adjustment($u['pharmacist'], record_count($u['dispenser'], $b, 0), true);
    same(0, balance($places['OPD'], $b));
    same(1, val('SELECT COUNT(*) FROM review_items WHERE resolved_at IS NOT NULL'));
});
test('An offline entry can be sent only by the person who made it', function () use ($u) {
    supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    refused('another user', fn() => post_offline_entry($u['pharmacist'], offline_entry()));
});
test('Damaged offline entries are refused and save nothing', function () use ($u) {
    supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    foreach ([null, 'text', [], offline_entry(['ref' => 'x']), offline_entry(['items' => []]), offline_entry(['items' => [['medicine' => 1]]]), offline_entry(['patient' => ['id' => 99999]])] as $bad) {
        refused('incomplete', fn() => post_offline_entry($u['dispenser'], $bad));
    }
    refused('ahead', fn() => post_offline_entry($u['dispenser'], offline_entry(['captured_at' => date('c', time() + 86400)])));
    same(0, val('SELECT COUNT(*) FROM patients'));
});
test('An offline entry from a blocked batch is kept and flagged', function () use ($u) {
    $b = supply('PARA', 1000);
    send('dispenser', 'PARA', 100);
    $entry = offline_entry();
    set_batch_blocked($u['pharmacist'], $b, true, 'Recall');
    post_offline_entry($u['dispenser'], $entry);
    same('UNUSABLE', val('SELECT kind FROM review_items'));
});

// ----------------------------------------------------------------- reports

group('Reports and backup');

test('Consumption leaves out days without stock', function () {
    $day = 86400;
    same(10, days_in_stock([[0, 100], [5 * $day, -100], [15 * $day, 50]], 0, 20 * $day), 'days in stock');
    same(20, days_in_stock([[-10 * $day, 100]], 0, 20 * $day), 'days in stock');
});
$planted = [];
test('Demo data has 60 patients and 200 dispensing records', function () use (&$planted) {
    foreach (['users', 'medicines', 'locations'] as $table) {
        q("SET FOREIGN_KEY_CHECKS = 0");
        db()->exec("TRUNCATE $table");
        q("SET FOREIGN_KEY_CHECKS = 1");
    }
    db()->exec("DELETE FROM sequences");
    $planted = load_demo();
    same([60, 200, 10], [val('SELECT COUNT(*) FROM patients'), val('SELECT COUNT(*) FROM dispensings'), count($planted)]);
}, false);
test('Table 4: 1,000 tablets = 600 + 300 + 75 + 5 + 20', function () {
    $t = trace_batch((int) val("SELECT id FROM batches WHERE number = 'B-104'"));
    same(['supplied' => 1000, 'on_hand' => 675, 'dispensed' => 300, 'losses' => 5, 'counts' => 0, 'transit' => 0, 'review' => 20, 'accounted' => 1000], $t['totals']);
    same(20, $t['people'], 'patients');
}, false);
test('Every batch is fully accounted for', function () {
    foreach (all('SELECT id, number FROM batches') as $b) {
        $t = trace_batch((int) $b['id'])['totals'];
        same($t['supplied'], $t['accounted'], "batch {$b['number']}");
    }
}, false);
test('The reconciliation report finds all 10 planted errors and no others', function () use (&$planted) {
    $found = array_values(array_filter(reconciliation(date('Y-m-d', strtotime('-70 days')), today()), fn($r) => $r['unexplained'] !== 0));
    $key = fn($r) => "{$r['location_id']}-{$r['medicine_id']}:{$r['unexplained']}";
    $a = array_map($key, $planted);
    $b = array_map($key, $found);
    sort($a);
    sort($b);
    same($a, $b, 'differences');
}, false);
test('The report still shows each error after the counts are approved', function () use (&$planted) {
    $user = load_user((int) val("SELECT id FROM users WHERE username = 'pharmacist2'"));
    foreach (all("SELECT id FROM adjustments WHERE status = 'PENDING' AND kind = 'COUNT'") as $a) {
        decide_adjustment($user, (int) $a['id'], true);
    }
    $rows = array_filter(reconciliation(date('Y-m-d', strtotime('-70 days')), today()), fn($r) => $r['unexplained'] !== 0);
    same(10, count($rows));
    foreach ($rows as $r) {
        same(medicine_balance((int) $r['location_id'], (int) $r['medicine_id']), $r['on_hand'], 'on hand');
    }
});
test('Report totals match an independent tally of the records', function () {
    $start = date('Y-m-d', strtotime('-70 days'));
    $tally = [];
    foreach (all('SELECT h.location_id, l.medicine_id, d.quantity FROM dispensings d JOIN handovers h ON h.id = d.handover_id JOIN prescription_lines l ON l.id = d.line_id') as $d) {
        $k = "{$d['location_id']}-{$d['medicine_id']}";
        $tally[$k] = ($tally[$k] ?? 0) + $d['quantity'];
    }
    foreach (reconciliation($start, today()) as $r) {
        same($tally["{$r['location_id']}-{$r['medicine_id']}"] ?? 0, $r['dispensed'], $r['location'] . ' ' . $r['label']);
    }
    same(array_sum($tally), array_sum(array_column(dispensing_summary($start, today()), 'quantity')));
}, false);
test('A period report starts with the closing balance of the period before', function () {
    $middle = date('Y-m-d', strtotime('-30 days'));
    $first = array_column(reconciliation(date('Y-m-d', strtotime('-70 days')), $middle), null, 'label');
    $before = reconciliation(date('Y-m-d', strtotime('-70 days')), $middle);
    $after = reconciliation(date('Y-m-d', strtotime('-29 days')), today());
    $close = [];
    foreach ($before as $r) {
        $close["{$r['location_id']}-{$r['medicine_id']}"] = $r['on_hand'];
    }
    foreach ($after as $r) {
        same($close["{$r['location_id']}-{$r['medicine_id']}"] ?? 0, $r['opening'], $r['location'] . ' ' . $r['label']);
    }
}, false);
test('A backup is encrypted, needs the right passphrase and restores everything', function () {
    $before = [];
    foreach (BACKUP_TABLES as $table) {
        $before[$table] = all("SELECT * FROM $table");
    }
    $file = make_backup('correct horse battery');
    same(false, str_contains($file, 'Test Patient'), 'readable text');
    refused('passphrase is wrong', fn() => restore_backup($file, 'wrong passphrase'));
    refused('already has data', fn() => restore_backup($file, 'correct horse battery'));
    db()->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (BACKUP_TABLES as $table) {
        db()->exec("TRUNCATE $table");
    }
    db()->exec('SET FOREIGN_KEY_CHECKS = 1');
    restore_backup($file, 'correct horse battery');
    foreach (BACKUP_TABLES as $table) {
        same($before[$table], all("SELECT * FROM $table"), $table);
    }
}, false);

// -------------------------------------------------------------- dashboards

group('Dashboards');

require __DIR__ . '/../includes/dashboard.php';
restore_exception_handler();
test('Patients each day agree with a separate count of the records', function () {
    $start = date('Y-m-d', strtotime('-60 days'));
    $seen = [];
    foreach (dispensing_register($start, today()) as $r) {
        $seen[substr($r['occurred_at'], 0, 10)][$r['patient_id']] = true;
    }
    $days = patients_by_day($start, today());
    same(61, count($days), 'number of days');
    foreach ($days as $day => $n) {
        same(count($seen[$day] ?? []), $n, $day);
    }
}, false);
test('A reversed entry no longer counts as a patient served', function () {
    $place = (int) val("SELECT id FROM locations WHERE code = 'EYE'");
    $start = date('Y-m-d', strtotime('-60 days'));
    $before = patients_served($start, today(), $place);
    $user = load_user((int) val("SELECT id FROM users WHERE username = 'pharmacist'"));
    $patient = (int) val('SELECT p.patient_id FROM handovers h JOIN prescriptions p ON p.id = h.prescription_id WHERE h.location_id = ? LIMIT 1', [$place]);
    foreach (all("SELECT s.id FROM stock_movements s JOIN dispensings d ON d.id = s.dispensing_id JOIN handovers h ON h.id = d.handover_id JOIN prescriptions p ON p.id = h.prescription_id WHERE p.patient_id = ?", [$patient]) as $m) {
        reverse_movement($user, (int) $m['id'], 'Test');
    }
    same($before - 1, patients_served($start, today(), $place));
});
test('The share filled on the first visit counts part supplies as not filled', function () {
    $start = date('Y-m-d', strtotime('-60 days'));
    $fill = first_visit_fill($start, today());
    same((int) val('SELECT COUNT(DISTINCT prescription_id) FROM handovers'), $fill['total'], 'total');
    same((int) val('SELECT COUNT(DISTINCT prescription_id) FROM unmet_requests x JOIN handovers h ON h.id = x.handover_id'), $fill['total'] - $fill['filled'], 'not filled');
}, false);
test('Every role can open its dashboard, and only dispensing staff see names', function () {
    if (!val("SELECT id FROM users WHERE username = 'admin'")) {
        insert('users', ['username' => 'admin', 'full_name' => 'Admin', 'role' => 'ADMIN', 'password_hash' => password_hash(DEMO_PASSWORD, PASSWORD_DEFAULT), 'must_change_password' => 0]);
    }
    $address = '127.0.0.1:8099';
    $log = tempnam(sys_get_temp_dir(), 'dgmh');
    $server = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-S', $address, '-t', dirname(__DIR__)], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'w']], $pipes);
    try {
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', 8099); $i++) {
            usleep(100000);
        }
        foreach (['pharmacist' => 'Pharmacy', 'stores' => 'Main store', 'dispenser' => 'Dispensing', 'nurse.male' => 'Ward', 'receiver.mlowe' => 'Facility stock', 'manager' => 'Management', 'admin' => 'System'] as $username => $title) {
            $cookie = '';
            $open = function (string $url, array $form = []) use ($address, &$cookie) {
                $options = ['ignore_errors' => true, 'follow_location' => 0, 'header' => "Cookie: $cookie\r\nContent-Type: application/x-www-form-urlencoded"];
                $page = file_get_contents("http://$address/$url", false, stream_context_create(['http' => $options + ($form ? ['method' => 'POST', 'content' => http_build_query($form)] : [])]));
                foreach ($http_response_header as $line) {
                    if (preg_match('/^Set-Cookie: (dgmh_session=[^;]+)/i', $line, $m)) {
                        $cookie = $m[1];
                    }
                }
                return $page;
            };
            preg_match('/name="csrf" value="(\w+)"/', $open('login.php'), $m);
            $open('login.php', ['csrf' => $m[1], 'once' => 'x', 'action' => 'login', 'username' => $username, 'password' => DEMO_PASSWORD]);
            foreach ([7, 30, 90] as $days) {
                $page = $open("index.php?days=$days");
                same(true, str_contains($page, "<h1>$title dashboard</h1>") && str_contains($page, '</html>'), "$username page");
                same(0, preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Something went wrong/', $page), "$username error");
                if (!in_array($username, ['dispenser', 'nurse.male'], true)) {
                    same(false, str_contains($page, 'Test Patient'), "$username sees a patient name");
                }
            }
        }
    } finally {
        proc_terminate($server);
        proc_close($server);
        unlink($log);
    }
}, false);

// ------------------------------------------- two people at the same moment

group('Two users at the same time');

test('Eight users who want the last 20 tablets: only one gets them', function () {
    $dispenser = load_user((int) val("SELECT id FROM users WHERE username = 'dispenser'"));
    $stores = load_user((int) val("SELECT id FROM users WHERE username = 'stores'"));
    $pharmacist = load_user((int) val("SELECT id FROM users WHERE username = 'pharmacist'"));
    $id = insert('medicines', ['code' => 'RACE', 'name' => 'Race test', 'form' => 'tablet', 'unit' => 'tablet']);
    receive_stock($stores, $id, 'RACE-1', days(100), 20, 'S', 'RACE');
    $v = request_medicine($dispenser, [['medicine' => $id, 'quantity' => 20]]);
    approve_voucher($pharmacist, $v);
    issue_voucher($stores, $v);
    receive_voucher($dispenser, $v, [voucher_allocations($v)[0]['id'] => 20]);
    $rxs = [];
    for ($i = 0; $i < 8; $i++) {
        $rxs[] = create_prescription($dispenser, register_patient($dispenser, "Race $i", 'F', 1990), 'C', [['medicine' => $id, 'quantity' => 20]]);
    }
    $jobs = [];
    $start = microtime(true) + 1;
    foreach ($rxs as $rx) {
        $pipes = [];
        $jobs[] = [proc_open([PHP_BINARY, __DIR__ . '/race_worker.php', (string) $rx, sprintf('%.4F', $start)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
    }
    $results = [];
    foreach ($jobs as [$process, $pipes]) {
        $results[] = trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
        proc_close($process);
    }
    $count = array_count_values($results);
    same(['ok' => 1, 'refused' => 7], ['ok' => $count['ok'] ?? 0, 'refused' => $count['refused'] ?? 0], 'results ' . json_encode($results));
    same(0, medicine_balance((int) $dispenser['location_id'], $id));
}, false);

echo "\n" . str_repeat('-', 60) . "\n$passed passed, " . count($failed) . " failed\n";
foreach ($failed as $name) {
    echo "  $name\n";
}
exit($failed ? 1 : 0);
