<?php
// Started eight times at once by run_tests.php. Each copy tries to dispense
// the same last tablets for a different prescription.
if (PHP_SAPI !== 'cli') {
    exit;
}
// Set first, so no settings file can point the tests at a real database.
define('DB_NAME', 'dgmh_test');
putenv('DGMH_DB_NAME=dgmh_test');
require __DIR__ . '/../includes/services.php';
$user = load_user((int) val("SELECT id FROM users WHERE username = 'dispenser'"));
$rx = (int) $argv[1];
$line = prescription_lines($rx)[0];
$batch = (int) val("SELECT id FROM batches WHERE number = 'RACE-1'");
// Wait for the shared start time, so all copies post at the same instant.
$wait = (float) $argv[2] - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1000000));
}
try {
    dispense($user, $rx, [['line' => $line['id'], 'batch' => $batch, 'quantity' => 20]],
        ['client_ref' => uuid(), 'collected_by' => 'PATIENT', 'label_checked' => 1, 'instructions_given' => 1]);
    echo 'ok';
} catch (RuleError $error) {
    echo 'refused';
}
