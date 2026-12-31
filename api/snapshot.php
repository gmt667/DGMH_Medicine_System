<?php
// The copy a device keeps for offline work: only this location's stock,
// patients seen here in the last six months, and their open prescriptions.
require __DIR__ . '/../includes/web.php';
start_session();
security_headers();
header('Content-Type: application/json');
$user = current_user();
if (!$user || $user['must_change_password'] || !can_dispense($user)) {
    http_response_code($user ? 403 : 401);
    exit('{}');
}
$place = (int) $user['location_id'];
$medicines = array_map(fn($m) => ['id' => (int) $m['id'], 'name' => medicine_label($m), 'unit' => $m['unit']],
    all('SELECT * FROM medicines WHERE is_active = 1 ORDER BY name, strength'));
$batches = array_map(fn($b) => ['id' => (int) $b['id'], 'medicine' => (int) $b['medicine_id'], 'number' => $b['number'], 'expiry' => $b['expiry_date'], 'balance' => $b['balance']],
    batches_in_stock($place, null, true));
$patients = all("SELECT p.id, p.number, p.name, p.sex, p.birth_year FROM patients p
    WHERE (p.location_id = ? AND p.created_at > DATE_SUB(NOW(), INTERVAL 180 DAY))
       OR EXISTS (SELECT 1 FROM prescriptions x WHERE x.patient_id = p.id AND x.location_id = ? AND (x.status = 'OPEN' OR x.created_at > DATE_SUB(NOW(), INTERVAL 180 DAY)))
    ORDER BY p.id DESC LIMIT 2000", [$place, $place]);
$prescriptions = [];
foreach (all("SELECT id, number, patient_id FROM prescriptions WHERE location_id = ? AND status = 'OPEN' ORDER BY id DESC LIMIT 500", [$place]) as $p) {
    $prescriptions[] = ['id' => (int) $p['id'], 'number' => $p['number'], 'patient' => (int) $p['patient_id'],
        'lines' => array_map(fn($l) => ['medicine' => (int) $l['medicine_id'], 'owed' => $l['owed']], prescription_lines((int) $p['id']))];
}
audit($user, 'Copy for offline work', $user['location_name'], count($patients) . ' patients');
echo json_encode(['user' => $user['username'], 'name' => $user['full_name'], 'location' => $place, 'location_name' => $user['location_name'],
    'medicines' => $medicines, 'batches' => $batches, 'patients' => $patients, 'prescriptions' => $prescriptions], JSON_THROW_ON_ERROR);
