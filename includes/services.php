<?php
// Every rule that changes stock lives in this file. The screens, the offline
// queue, the demo data and the tests all call these functions, so there is
// only one set of rules. Each function is one transaction.

require_once __DIR__ . '/db.php';

const COUNTER_ROLES = ['DISPENSER', 'NURSE', 'RECEIVER', 'PHARMACIST'];

// ------------------------------------------------------------------ helpers

function audit(?array $user, string $action, string $target = '', string $detail = ''): void
{
    insert('audit_log', [
        'user_id' => $user['id'] ?? null, 'action' => $action, 'target' => mb_substr($target, 0, 80),
        'detail' => mb_substr($detail, 0, 400), 'created_at' => now(),
    ]);
}

/** Next document number, for example RIV-00031. Call inside a transaction. */
function next_number(string $prefix): string
{
    q('INSERT INTO sequences (name, value) VALUES (?, 1) ON DUPLICATE KEY UPDATE value = value + 1', [$prefix]);
    return sprintf('%s-%05d', $prefix, val('SELECT value FROM sequences WHERE name = ?', [$prefix]));
}

function main_store(): array
{
    $store = one("SELECT * FROM locations WHERE kind = 'STORE' ORDER BY id LIMIT 1");
    if (!$store) {
        throw new RuleError('The main store has not been set up.');
    }
    return $store;
}

/** Load a user with the details of the place where they work. */
function load_user(int $id): ?array
{
    return one('SELECT u.*, l.name AS location_name, l.kind AS location_kind
                FROM users u LEFT JOIN locations l ON l.id = u.location_id WHERE u.id = ?', [$id]);
}

function can_dispense(array $user): bool
{
    return $user['is_active'] && in_array($user['role'], ['PHARMACIST', 'DISPENSER', 'NURSE'], true)
        && $user['location_id'] && $user['location_kind'] !== 'STORE';
}

function require_role(array $user, array $roles): void
{
    if (!$user['is_active'] || !in_array($user['role'], $roles, true)) {
        throw new NotAllowed('Your role does not allow this action.');
    }
}

function require_location(array $user, int $locationId): void
{
    if ((int) $user['location_id'] !== $locationId) {
        throw new NotAllowed('You can only do this for your own location.');
    }
}

function require_dispenser(array $user): void
{
    if (!can_dispense($user)) {
        throw new NotAllowed('Your role or location does not allow dispensing.');
    }
}

function require_outside_store(array $user): void
{
    require_role($user, COUNTER_ROLES);
    if (!$user['location_id'] || $user['location_kind'] === 'STORE') {
        throw new NotAllowed('Only a dispensary, ward or linked facility can do this.');
    }
}

/** Allow only one stock posting at a time for a location. */
function lock_location(int $id): void
{
    val('SELECT id FROM locations WHERE id = ? FOR UPDATE', [$id]);
}

function whole($value, string $label = 'Quantity', int $minimum = 1): int
{
    $text = trim((string) $value);
    if (!preg_match('/^-?\d{1,9}$/', $text)) {
        throw new RuleError("$label must be a whole number.");
    }
    if ((int) $text < $minimum) {
        throw new RuleError("$label must be $minimum or more.");
    }
    if ((int) $text > 10000000) {
        throw new RuleError("$label is too large. Check the entry.");
    }
    return (int) $text;
}

function text($value, string $label, int $max = 250): string
{
    $value = trim((string) $value);
    if ($value === '') {
        throw new RuleError("$label is required.");
    }
    if (mb_strlen($value) > $max) {
        throw new RuleError("$label is too long. Use $max characters or fewer.");
    }
    return $value;
}

function optional($value, string $label, int $max = 250): string
{
    $value = trim((string) $value);
    return $value === '' ? '' : text($value, $label, $max);
}

function valid_date($value, string $label): string
{
    $date = DateTime::createFromFormat('!Y-m-d', trim((string) $value));
    if (!$date || $date->format('Y-m-d') !== trim((string) $value)) {
        throw new RuleError("$label is not a valid date.");
    }
    return $date->format('Y-m-d');
}

function medicine(int $id): array
{
    $row = one('SELECT * FROM medicines WHERE id = ?', [$id]);
    if (!$row) {
        throw new RuleError('Choose a medicine from the list.');
    }
    return $row;
}

function medicine_label(array $m): string
{
    return trim(implode(' ', array_filter([$m['name'], $m['strength'], $m['form']])));
}

function batch(int $id): array
{
    $row = one('SELECT b.*, m.name, m.strength, m.form, m.unit FROM batches b
                JOIN medicines m ON m.id = b.medicine_id WHERE b.id = ?', [$id]);
    if (!$row) {
        throw new RuleError('Choose a batch from the list.');
    }
    $row['label'] = medicine_label($row);
    return $row;
}

function is_usable(array $batch): bool
{
    return $batch['status'] === 'USABLE' && $batch['expiry_date'] > today();
}

/** Add one row to the ledger. Every stock change passes through here. */
function post_movement(int $locationId, array $batch, string $kind, int $quantity, string $reference, array $user,
                       array $extra = []): int
{
    return insert('stock_movements', $extra + [
        'medicine_id' => $batch['medicine_id'], 'batch_id' => $batch['id'], 'location_id' => $locationId,
        'kind' => $kind, 'quantity' => $quantity, 'reference' => $reference, 'user_id' => $user['id'],
        'occurred_at' => now(), 'posted_at' => now(),
    ]);
}

function balance(int $locationId, int $batchId): int
{
    return (int) val('SELECT COALESCE(SUM(quantity), 0) FROM stock_movements WHERE location_id = ? AND batch_id = ?',
        [$locationId, $batchId]);
}

function medicine_balance(int $locationId, int $medicineId): int
{
    return (int) val('SELECT COALESCE(SUM(quantity), 0) FROM stock_movements WHERE location_id = ? AND medicine_id = ?',
        [$locationId, $medicineId]);
}

/** Batches with stock at a location, earliest expiry first. */
function batches_in_stock(int $locationId, ?int $medicineId = null, bool $usableOnly = false): array
{
    $sql = 'SELECT b.*, m.name, m.strength, m.form, m.unit, SUM(s.quantity) AS balance
            FROM stock_movements s JOIN batches b ON b.id = s.batch_id JOIN medicines m ON m.id = b.medicine_id
            WHERE s.location_id = ?';
    $params = [$locationId];
    if ($medicineId) {
        $sql .= ' AND s.medicine_id = ?';
        $params[] = $medicineId;
    }
    if ($usableOnly) {
        $sql .= " AND b.status = 'USABLE' AND b.expiry_date > ?";
        $params[] = today();
    }
    $rows = all($sql . ' GROUP BY b.id HAVING balance > 0 ORDER BY b.expiry_date, b.id', $params);
    foreach ($rows as &$row) {
        $row['balance'] = (int) $row['balance'];
        $row['label'] = medicine_label($row);
    }
    return $rows;
}

function usable_stock(int $locationId, int $medicineId): int
{
    return array_sum(array_column(batches_in_stock($locationId, $medicineId, true), 'balance'));
}

/**
 * First Expiry, First Out (FEFO).
 * Returns the batches to use and the quantity that could not be filled.
 */
function fefo(int $locationId, int $medicineId, int $quantity): array
{
    $plan = [];
    $left = $quantity;
    foreach (batches_in_stock($locationId, $medicineId, true) as $batch) {
        if ($left <= 0) {
            break;
        }
        $take = min($batch['balance'], $left);
        $plan[] = ['batch' => $batch, 'quantity' => $take];
        $left -= $take;
    }
    return ['plan' => $plan, 'short' => $left];
}

// ---------------------------------------------------------- supplier receipts

function receive_stock(array $user, int $medicineId, $batchNumber, $expiry, $quantity, $supplier, $reference,
                       bool $opening = false, ?string $when = null): int
{
    return transaction(function () use ($user, $medicineId, $batchNumber, $expiry, $quantity, $supplier, $reference, $opening, $when) {
        require_role($user, ['STORES']);
        $store = main_store();
        require_location($user, (int) $store['id']);
        lock_location((int) $store['id']);
        $medicine = medicine($medicineId);
        $number = mb_strtoupper(text($batchNumber, 'Batch number', 40));
        $expiry = valid_date($expiry, 'Expiry date');
        $quantity = whole($quantity);
        $supplier = text($supplier, 'Supplier', 120);
        $reference = text($reference, 'Reference', 60);
        if ($expiry <= today()) {
            throw new RuleError('This batch has already expired. Do not add it to usable stock.');
        }
        $batch = one('SELECT * FROM batches WHERE medicine_id = ? AND number = ?', [$medicineId, $number]);
        if (!$batch) {
            $id = insert('batches', ['medicine_id' => $medicineId, 'number' => $number, 'expiry_date' => $expiry, 'supplier' => $supplier]);
            $batch = batch($id);
        } elseif ($batch['expiry_date'] !== $expiry) {
            throw new RuleError("Batch $number is already recorded with expiry date "
                . date('d/m/Y', strtotime($batch['expiry_date'])) . '. Check the label.');
        } elseif (!is_usable($batch)) {
            throw new RuleError("Batch $number is blocked.");
        }
        $kind = $opening ? 'OPENING' : 'RECEIPT';
        $repeat = val('SELECT s.id FROM stock_movements s LEFT JOIN stock_movements r ON r.reverses_id = s.id
                       WHERE s.batch_id = ? AND s.kind = ? AND s.reference = ? AND s.reverses_id IS NULL AND r.id IS NULL',
            [$batch['id'], $kind, $reference]);
        if ($repeat) {
            throw new RuleError("Reference $reference has already been recorded for this batch.");
        }
        $id = post_movement((int) $store['id'], $batch, $kind, $quantity, $reference, $user, ['occurred_at' => $when ?? now()]);
        audit($user, 'Receive stock', $reference, "$quantity x " . medicine_label($medicine) . ", batch $number");
        return $id;
    });
}

// ------------------------------------------------------------------ vouchers

/** Check a list of ['medicine' => id, 'quantity' => n]. */
function clean_lines(array $lines): array
{
    $clean = [];
    foreach ($lines as $line) {
        $medicine = medicine((int) $line['medicine']);
        if (isset($clean[$medicine['id']])) {
            throw new RuleError(medicine_label($medicine) . ' appears twice. Use one line for each medicine.');
        }
        if (!$medicine['is_active']) {
            throw new RuleError(medicine_label($medicine) . ' is no longer in use.');
        }
        $clean[$medicine['id']] = [
            'medicine' => (int) $medicine['id'], 'quantity' => whole($line['quantity'], 'Quantity for ' . medicine_label($medicine)),
            'instructions' => optional($line['instructions'] ?? '', 'Instructions', 200),
        ];
    }
    if (!$clean) {
        throw new RuleError('Add at least one medicine.');
    }
    return array_values($clean);
}

function request_medicine(array $user, array $lines, string $paperNumber = '', string $comments = '', ?string $when = null): int
{
    return transaction(function () use ($user, $lines, $paperNumber, $comments, $when) {
        require_outside_store($user);
        $lines = clean_lines($lines);
        $number = next_number('RIV');
        $id = insert('vouchers', [
            'number' => $number, 'paper_number' => optional($paperNumber, 'Paper RIV number', 30),
            'source_id' => main_store()['id'], 'destination_id' => $user['location_id'], 'requested_by' => $user['id'],
            'requested_at' => $when ?? now(), 'comments' => optional($comments, 'Comments'),
        ]);
        foreach ($lines as $line) {
            insert('voucher_lines', [
                'voucher_id' => $id, 'medicine_id' => $line['medicine'], 'requested' => $line['quantity'],
                'stock_balance' => medicine_balance((int) $user['location_id'], $line['medicine']),
            ]);
        }
        audit($user, 'Request medicine', $number, count($lines) . ' item(s) for ' . $user['location_name']);
        return $id;
    });
}

/** Lock a voucher and check that it is still at the expected stage. */
function voucher_at(int $id, string $status): array
{
    $voucher = one('SELECT * FROM vouchers WHERE id = ? FOR UPDATE', [$id]);
    if (!$voucher) {
        throw new RuleError('This voucher was not found.');
    }
    if ($voucher['status'] !== $status) {
        throw new RuleError("{$voucher['number']} has already moved to another stage. Refresh the page.");
    }
    return $voucher;
}

function voucher_lines(int $voucherId): array
{
    $rows = all('SELECT vl.*, m.name, m.strength, m.form, m.unit FROM voucher_lines vl
                 JOIN medicines m ON m.id = vl.medicine_id WHERE vl.voucher_id = ? ORDER BY vl.id', [$voucherId]);
    foreach ($rows as &$row) {
        $row['label'] = medicine_label($row);
    }
    return $rows;
}

function voucher_allocations(int $voucherId): array
{
    $rows = all('SELECT a.*, b.number AS batch_number, b.expiry_date, b.medicine_id, m.name, m.strength, m.form, m.unit
                 FROM voucher_allocations a JOIN voucher_lines vl ON vl.id = a.line_id
                 JOIN batches b ON b.id = a.batch_id JOIN medicines m ON m.id = b.medicine_id
                 WHERE vl.voucher_id = ? ORDER BY a.id', [$voucherId]);
    foreach ($rows as &$row) {
        $row['label'] = medicine_label($row);
        $row['outstanding'] = outstanding($row);
    }
    return $rows;
}

/** Issued stock not yet counted or explained. A negative value is an excess. */
function outstanding(array $allocation): int
{
    return $allocation['issued'] - ($allocation['received'] ?? 0) - $allocation['resolved'];
}

/** $quantities: line id => approved quantity. A missing line keeps the request. */
function approve_voucher(array $user, int $id, array $quantities = [], string $note = '', ?string $when = null): void
{
    transaction(function () use ($user, $id, $quantities, $note, $when) {
        require_role($user, ['PHARMACIST']);
        $voucher = voucher_at($id, 'REQUESTED');
        if ($voucher['requested_by'] == $user['id']) {
            throw new NotAllowed('You cannot approve your own request.');
        }
        $total = 0;
        foreach (voucher_lines($id) as $line) {
            $approved = whole($quantities[$line['id']] ?? $line['requested'], 'Approved quantity for ' . $line['label'], 0);
            if ($approved > $line['requested']) {
                throw new RuleError("Approved quantity for {$line['label']} is above the request.");
            }
            update('voucher_lines', (int) $line['id'], ['approved' => $approved]);
            $total += $approved;
        }
        if ($total === 0) {
            throw new RuleError('Nothing was approved. Use Reject instead.');
        }
        update('vouchers', $id, ['status' => 'APPROVED', 'approved_by' => $user['id'], 'approved_at' => $when ?? now(),
            'decision_note' => optional($note, 'Note')]);
        audit($user, 'Approve voucher', $voucher['number']);
    });
}

function reject_voucher(array $user, int $id, string $note): void
{
    transaction(function () use ($user, $id, $note) {
        require_role($user, ['PHARMACIST']);
        $voucher = voucher_at($id, 'REQUESTED');
        if ($voucher['requested_by'] == $user['id']) {
            throw new NotAllowed('You cannot decide your own request.');
        }
        $note = text($note, 'Reason');
        update('vouchers', $id, ['status' => 'REJECTED', 'approved_by' => $user['id'], 'approved_at' => now(), 'decision_note' => $note]);
        audit($user, 'Reject voucher', $voucher['number'], $note);
    });
}

/** The requester takes back a request that nobody has decided yet. */
function withdraw_request(array $user, int $id, string $reason): void
{
    transaction(function () use ($user, $id, $reason) {
        $voucher = voucher_at($id, 'REQUESTED');
        if ($voucher['requested_by'] != $user['id']) {
            throw new NotAllowed('Only the person who made the request can withdraw it.');
        }
        $reason = text($reason, 'Reason', 200);
        update('vouchers', $id, ['status' => 'REJECTED', 'approved_by' => $user['id'], 'approved_at' => now(), 'decision_note' => "Withdrawn: $reason"]);
        audit($user, 'Withdraw request', $voucher['number'], $reason);
    });
}

/** Take the approved quantities from the batches that expire first. */
function issue_voucher(array $user, int $id, string $collectedBy = '', ?string $when = null): void
{
    transaction(function () use ($user, $id, $collectedBy, $when) {
        require_role($user, ['STORES']);
        $voucher = voucher_at($id, 'APPROVED');
        $source = (int) $voucher['source_id'];
        require_location($user, $source);
        lock_location($source);
        $issued = 0;
        foreach (voucher_lines($id) as $line) {
            foreach (fefo($source, (int) $line['medicine_id'], (int) $line['approved'])['plan'] as $part) {
                $allocation = insert('voucher_allocations', [
                    'line_id' => $line['id'], 'batch_id' => $part['batch']['id'], 'issued' => $part['quantity'],
                ]);
                post_movement($source, $part['batch'], 'ISSUE', -$part['quantity'], $voucher['number'], $user,
                    ['allocation_id' => $allocation, 'occurred_at' => $when ?? now()]);
                $issued += $part['quantity'];
            }
        }
        if ($issued === 0) {
            throw new RuleError('The main store has no usable stock for any item on this voucher.');
        }
        update('vouchers', $id, ['status' => 'TRANSIT', 'issued_by' => $user['id'], 'issued_at' => $when ?? now(),
            'collected_by' => optional($collectedBy, 'Collected by', 100)]);
        audit($user, 'Issue voucher', $voucher['number'], "$issued units");
    });
}

/** $counts: allocation id => quantity counted on arrival. */
function receive_voucher(array $user, int $id, array $counts, ?string $when = null): void
{
    transaction(function () use ($user, $id, $counts, $when) {
        $voucher = voucher_at($id, 'TRANSIT');
        $isReturn = $voucher['kind'] === 'RETURN';
        require_role($user, $isReturn ? ['STORES'] : COUNTER_ROLES);
        $place = (int) $voucher['destination_id'];
        require_location($user, $place);
        if ($voucher['issued_by'] == $user['id']) {
            throw new NotAllowed('The person who issued the medicine cannot also confirm its arrival.');
        }
        lock_location($place);
        $differs = false;
        foreach (voucher_allocations($id) as $part) {
            if (!isset($counts[$part['id']]) || trim((string) $counts[$part['id']]) === '') {
                throw new RuleError("Enter the quantity counted for {$part['label']}, batch {$part['batch_number']}.");
            }
            $counted = whole($counts[$part['id']], "Count for {$part['label']}", 0);
            update('voucher_allocations', (int) $part['id'], ['received' => $counted]);
            if ($counted > 0) {
                post_movement($place, ['id' => $part['batch_id'], 'medicine_id' => $part['medicine_id']],
                    $isReturn ? 'RETURN_IN' : 'TRANSFER_IN', $counted, $voucher['number'], $user,
                    ['allocation_id' => $part['id'], 'occurred_at' => $when ?? now()]);
            }
            $differs = $differs || $counted !== (int) $part['issued'];
        }
        update('vouchers', $id, ['status' => $differs ? 'DISCREPANCY' : 'RECEIVED', 'received_by' => $user['id'], 'received_at' => $when ?? now()]);
        audit($user, 'Receive voucher', $voucher['number'], $differs ? 'Difference found' : 'All quantities match');
    });
}

const OUTCOMES = [
    'FOUND' => 'Found and received later',
    'RETURNED' => 'Never left the sender, or was brought back',
    'LOST' => 'Confirmed lost in transit',
    'UNDER_ISSUED' => 'Sender issued more than was recorded',
];

/** Explain all or part of the difference between issue and receipt. */
function resolve_discrepancy(array $user, int $allocationId, string $outcome, $quantity, string $note): void
{
    transaction(function () use ($user, $allocationId, $outcome, $quantity, $note) {
        require_role($user, ['PHARMACIST']);
        $voucherId = (int) val('SELECT vl.voucher_id FROM voucher_allocations a JOIN voucher_lines vl ON vl.id = a.line_id WHERE a.id = ?', [$allocationId]);
        $voucher = voucher_at($voucherId, 'DISCREPANCY');
        if (in_array($user['id'], [$voucher['issued_by'], $voucher['received_by']])) {
            throw new NotAllowed('Someone who issued or received this voucher cannot resolve its difference.');
        }
        $part = one('SELECT * FROM voucher_allocations WHERE id = ? FOR UPDATE', [$allocationId]);
        $quantity = whole($quantity);
        $note = text($note, 'Explanation');
        if (!isset(OUTCOMES[$outcome])) {
            throw new RuleError('Choose what happened.');
        }
        $left = outstanding($part);
        $excess = $left < 0;
        if ($excess !== ($outcome === 'UNDER_ISSUED')) {
            throw new RuleError('That explanation does not fit this difference.');
        }
        if ($quantity > abs($left)) {
            throw new RuleError('Only ' . abs($left) . ' remain unexplained.');
        }
        $batch = batch((int) $part['batch_id']);
        $isReturn = $voucher['kind'] === 'RETURN';
        $extra = ['allocation_id' => $allocationId, 'reason' => $note];
        if ($outcome === 'FOUND') {
            lock_location((int) $voucher['destination_id']);
            post_movement((int) $voucher['destination_id'], $batch, $isReturn ? 'RETURN_IN' : 'TRANSFER_IN', $quantity, $voucher['number'], $user, $extra);
        } elseif ($outcome !== 'LOST') {
            $source = (int) $voucher['source_id'];
            lock_location($source);
            if ($excess && balance($source, (int) $batch['id']) < $quantity) {
                throw new RuleError("The sender's balance is too low for this correction. Count its stock first.");
            }
            post_movement($source, $batch, $isReturn ? 'RETURN_OUT' : 'ISSUE', $excess ? -$quantity : $quantity, $voucher['number'], $user, $extra);
        }
        update('voucher_allocations', $allocationId, ['resolved' => $part['resolved'] + ($excess ? -$quantity : $quantity)]);
        insert('discrepancy_resolutions', ['allocation_id' => $allocationId, 'outcome' => $outcome, 'quantity' => $quantity,
            'note' => $note, 'user_id' => $user['id'], 'created_at' => now()]);
        if (!array_filter(voucher_allocations($voucherId), fn($a) => $a['outstanding'] !== 0)) {
            update('vouchers', $voucherId, ['status' => 'CLOSED']);
        }
        audit($user, 'Resolve difference', $voucher['number'], OUTCOMES[$outcome] . ": $quantity. $note");
    });
}

/** Send unused medicine back. The main store then counts it. */
function return_to_store(array $user, int $batchId, $quantity, string $reason): int
{
    return transaction(function () use ($user, $batchId, $quantity, $reason) {
        require_outside_store($user);
        $place = (int) $user['location_id'];
        lock_location($place);
        $batch = batch($batchId);
        $quantity = whole($quantity);
        $reason = text($reason, 'Reason');
        if (balance($place, $batchId) < $quantity) {
            throw new RuleError('You cannot return more than the balance of this batch.');
        }
        $number = next_number('RET');
        $id = insert('vouchers', [
            'number' => $number, 'kind' => 'RETURN', 'source_id' => $place, 'destination_id' => main_store()['id'],
            'status' => 'TRANSIT', 'requested_by' => $user['id'], 'requested_at' => now(), 'issued_by' => $user['id'],
            'issued_at' => now(), 'comments' => $reason,
        ]);
        $line = insert('voucher_lines', ['voucher_id' => $id, 'medicine_id' => $batch['medicine_id'], 'requested' => $quantity, 'approved' => $quantity]);
        $part = insert('voucher_allocations', ['line_id' => $line, 'batch_id' => $batchId, 'issued' => $quantity]);
        post_movement($place, $batch, 'RETURN_OUT', -$quantity, $number, $user, ['allocation_id' => $part, 'reason' => $reason]);
        audit($user, 'Return to store', $number, "$quantity x {$batch['label']}. $reason");
        return $id;
    });
}

// ------------------------------------------------- patients and prescriptions

function is_uuid($value): bool
{
    return is_string($value) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $value) === 1;
}

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
    $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function register_patient(array $user, $name, $sex, $birthYear, string $number = '', ?string $clientRef = null, ?string $when = null): int
{
    return transaction(function () use ($user, $name, $sex, $birthYear, $number, $clientRef, $when) {
        require_dispenser($user);
        if ($clientRef && ($id = val('SELECT id FROM patients WHERE client_ref = ?', [$clientRef]))) {
            return (int) $id;
        }
        $details = check_patient_details($name, $sex, $birthYear);
        $number = mb_strtoupper(optional($number, 'Patient number', 30));
        if ($number !== '' && val('SELECT id FROM patients WHERE number = ?', [$number])) {
            throw new RuleError("Patient number $number is already registered. Search for it instead.");
        }
        $number = $number ?: next_number('P');
        $id = insert('patients', $details + [
            'number' => $number, 'location_id' => $user['location_id'],
            'registered_by' => $user['id'], 'client_ref' => $clientRef, 'created_at' => $when ?? now(),
        ]);
        audit($user, 'Register patient', $number);
        return $id;
    });
}

/** Correct a patient's details. The number never changes. */
function correct_patient(array $user, int $id, $name, $sex, $birthYear, string $reason): void
{
    transaction(function () use ($user, $id, $name, $sex, $birthYear, $reason) {
        require_dispenser($user);
        $old = one('SELECT * FROM patients WHERE id = ? FOR UPDATE', [$id]);
        if (!$old) {
            throw new RuleError('This patient was not found.');
        }
        if ($user['role'] !== 'PHARMACIST' && $old['location_id'] != $user['location_id']) {
            throw new NotAllowed('Only the location that registered this patient, or a pharmacist, can correct the details.');
        }
        $new = check_patient_details($name, $sex, $birthYear);
        $reason = text($reason, 'Reason', 200);
        $changed = array_keys(array_filter($new, fn($value, $key) => $value != $old[$key], ARRAY_FILTER_USE_BOTH));
        if (!$changed) {
            throw new RuleError('Nothing was changed.');
        }
        update('patients', $id, $new);
        // Managers can read the log, so it names the fields and not their contents.
        audit($user, 'Correct patient', $old['number'], 'Changed: ' . str_replace('_', ' ', implode(', ', $changed)));
    });
}

function check_patient_details($name, $sex, $birthYear): array
{
    $name = preg_replace('/\s+/', ' ', text($name, 'Patient name', 120));
    $birthYear = whole($birthYear, 'Year of birth', 1900);
    if ($birthYear > (int) date('Y')) {
        throw new RuleError('The year of birth cannot be in the future.');
    }
    if (!in_array($sex, ['F', 'M'], true)) {
        throw new RuleError("Choose the patient's sex.");
    }
    return ['name' => $name, 'sex' => $sex, 'birth_year' => $birthYear];
}

/** Find an earlier prescription for the same medicine, to stop double supply. */
function recent_repeat(int $patientId, array $medicineIds, string $writtenOn): ?array
{
    $marks = implode(',', array_fill(0, count($medicineIds), '?'));
    return one("SELECT p.number, p.written_on, m.name, m.strength, m.form FROM prescription_lines l
                JOIN prescriptions p ON p.id = l.prescription_id JOIN medicines m ON m.id = l.medicine_id
                WHERE p.patient_id = ? AND p.status <> 'CLOSED' AND l.medicine_id IN ($marks)
                AND p.written_on >= DATE_SUB(?, INTERVAL " . REPEAT_DAYS . ' DAY) ORDER BY p.id DESC LIMIT 1',
        [$patientId, ...$medicineIds, $writtenOn]);
}

function create_prescription(array $user, int $patientId, $prescriber, array $lines, ?string $writtenOn = null,
                             bool $confirmRepeat = false, ?string $when = null): int
{
    return transaction(function () use ($user, $patientId, $prescriber, $lines, $writtenOn, $confirmRepeat, $when) {
        require_dispenser($user);
        $patient = one('SELECT * FROM patients WHERE id = ? FOR UPDATE', [$patientId]);
        if (!$patient) {
            throw new RuleError('This patient was not found.');
        }
        $prescriber = text($prescriber, 'Prescriber', 100);
        $lines = clean_lines($lines);
        $writtenOn = $writtenOn ? valid_date($writtenOn, 'Prescription date') : today();
        if ($writtenOn > today()) {
            throw new RuleError('The prescription date cannot be in the future.');
        }
        if (!$confirmRepeat && ($earlier = recent_repeat($patientId, array_column($lines, 'medicine'), $writtenOn))) {
            throw new RuleError(medicine_label($earlier) . " is already on {$earlier['number']} ("
                . date('d/m/Y', strtotime($earlier['written_on']))
                . '). Open that prescription, or tick the box to confirm that this is a new one.');
        }
        $number = next_number('RX');
        $id = insert('prescriptions', [
            'number' => $number, 'patient_id' => $patientId, 'location_id' => $user['location_id'], 'prescriber' => $prescriber,
            'written_on' => $writtenOn, 'entered_by' => $user['id'], 'created_at' => $when ?? now(),
        ]);
        foreach ($lines as $line) {
            insert('prescription_lines', ['prescription_id' => $id, 'medicine_id' => $line['medicine'],
                'quantity' => $line['quantity'], 'instructions' => $line['instructions']]);
        }
        audit($user, 'Enter prescription', $number, "Patient {$patient['number']}");
        return $id;
    });
}

/** Prescription lines with the quantity given and the quantity still owed. */
function prescription_lines(int $prescriptionId): array
{
    $rows = all("SELECT l.*, m.name, m.strength, m.form, m.unit,
                   (SELECT COALESCE(-SUM(s.quantity), 0) FROM dispensings d JOIN stock_movements s ON s.dispensing_id = d.id
                    WHERE d.line_id = l.id) AS given
                 FROM prescription_lines l JOIN medicines m ON m.id = l.medicine_id
                 WHERE l.prescription_id = ? ORDER BY l.id", [$prescriptionId]);
    foreach ($rows as &$row) {
        $row['given'] = (int) $row['given'];
        $row['owed'] = max($row['quantity'] - $row['given'], 0);
        $row['label'] = medicine_label($row);
    }
    return $rows;
}

function refresh_prescription_status(int $id): void
{
    $owed = array_sum(array_column(prescription_lines($id), 'owed'));
    q("UPDATE prescriptions SET status = ? WHERE id = ? AND status <> 'CLOSED'", [$owed > 0 ? 'OPEN' : 'COMPLETE', $id]);
}

/**
 * Hand medicine to a patient and reduce stock in the same transaction.
 *
 * $items: list of ['line' => id, 'batch' => id, 'quantity' => n]
 * $details: client_ref, collected_by, guardian_name, label_checked,
 *           instructions_given, occurred_at, offline
 *
 * Online, a shortage stops the entry. Offline, the medicine has already been
 * handed over, so the record is kept and any problem is sent for review.
 * Returns ['id' => handover id, 'created' => false if it was already saved].
 */
function dispense(array $user, int $prescriptionId, array $items, array $details): array
{
    return transaction(function () use ($user, $prescriptionId, $items, $details) {
        require_dispenser($user);
        $place = (int) $user['location_id'];
        $offline = !empty($details['offline']);
        $ref = $details['client_ref'] ?? '';
        if (!is_uuid($ref)) {
            throw new RuleError('This entry has no valid reference. Open the prescription again.');
        }

        // Step 1. Wait for our turn, then check whether this was already saved.
        lock_location($place);
        $existing = one('SELECT * FROM handovers WHERE client_ref = ?', [$ref]);
        if ($existing) {
            if ($existing['user_id'] != $user['id']) {
                throw new NotAllowed('This entry belongs to another user.');
            }
            return ['id' => (int) $existing['id'], 'created' => false];
        }
        if (empty($details['label_checked']) || empty($details['instructions_given'])) {
            throw new RuleError('Check the label and give the instructions before handing over the medicine.');
        }
        $collector = $details['collected_by'] ?? '';
        if (!in_array($collector, ['PATIENT', 'GUARDIAN', 'WARD'], true)) {
            throw new RuleError('Choose who collected the medicine.');
        }
        $guardian = $collector === 'GUARDIAN' ? text($details['guardian_name'] ?? '', "Guardian's name", 100) : '';

        // Step 2. Lock the prescription and work out what is still owed.
        $prescription = one('SELECT * FROM prescriptions WHERE id = ? FOR UPDATE', [$prescriptionId]);
        if (!$prescription) {
            throw new RuleError('This prescription was not found.');
        }
        if ($prescription['status'] === 'CLOSED' && !$offline) {
            throw new RuleError('This prescription was closed.');
        }
        $lines = array_column(prescription_lines($prescriptionId), null, 'id');
        if (!$offline && array_sum(array_column($lines, 'owed')) === 0) {
            throw new RuleError('Everything on this prescription has already been given.');
        }

        // Step 3. Check each quantity against the prescription and the stock.
        $wanted = [];
        $byLine = array_fill_keys(array_keys($lines), 0);
        foreach ($items as $item) {
            $quantity = whole($item['quantity'], 'Quantity given', 0);
            if ($quantity === 0) {
                continue;
            }
            $line = (int) $item['line'];
            if (!isset($lines[$line])) {
                throw new RuleError('A medicine on this entry is not on the prescription.');
            }
            $wanted[$line][(int) $item['batch']] = ($wanted[$line][(int) $item['batch']] ?? 0) + $quantity;
            $byLine[$line] += $quantity;
        }
        $flags = [];
        foreach ($byLine as $line => $total) {
            if ($total > $lines[$line]['owed']) {
                if (!$offline) {
                    throw new RuleError("Only {$lines[$line]['owed']} of {$lines[$line]['label']} is still owed.");
                }
                $flags[] = ['OVER_SUPPLY', null, "{$prescription['number']}: $total {$lines[$line]['label']} given but only {$lines[$line]['owed']} owed."];
            }
        }
        $batches = [];
        foreach ($wanted as $line => $parts) {
            foreach ($parts as $batchId => $quantity) {
                $batch = $batches[$batchId] = batch($batchId);
                if ($batch['medicine_id'] != $lines[$line]['medicine_id']) {
                    throw new RuleError('The batch does not match the prescribed medicine.');
                }
                $available = balance($place, $batchId);
                if (!is_usable($batch)) {
                    if (!$offline) {
                        throw new RuleError("Batch {$batch['number']} is expired or blocked. Do not give it to a patient.");
                    }
                    $flags[] = ['UNUSABLE', $batchId, "{$prescription['number']}: $quantity given from batch {$batch['number']}, which is expired or blocked. Contact the patient."];
                }
                if ($quantity > $available) {
                    if (!$offline) {
                        throw new RuleError("Stock changed: only $available left in batch {$batch['number']}. Check the screen again.");
                    }
                    $flags[] = ['NEGATIVE', $batchId, "{$batch['label']}, batch {$batch['number']}: $quantity given but the balance was $available. Count this stock now."];
                }
            }
            if (!$offline) {
                $expected = [];
                foreach (fefo($place, (int) $lines[$line]['medicine_id'], $byLine[$line])['plan'] as $part) {
                    $expected[$part['batch']['id']] = $part['quantity'];
                }
                if ($expected != $parts) {
                    throw new RuleError('Stock changed while this page was open. Check the batches shown now.');
                }
            }
        }

        // Step 4. Save the patient record and the matching stock reduction.
        $when = $details['occurred_at'] ?? now();
        $handover = insert('handovers', [
            'client_ref' => $ref, 'prescription_id' => $prescriptionId, 'location_id' => $place, 'user_id' => $user['id'],
            'collected_by' => $collector, 'guardian_name' => $guardian, 'occurred_at' => $when, 'posted_at' => now(),
            'was_offline' => $offline ? 1 : 0,
        ]);
        foreach ($wanted as $line => $parts) {
            foreach ($parts as $batchId => $quantity) {
                $id = insert('dispensings', ['handover_id' => $handover, 'line_id' => $line, 'batch_id' => $batchId, 'quantity' => $quantity]);
                post_movement($place, $batches[$batchId], 'DISPENSE', -$quantity, $prescription['number'], $user,
                    ['dispensing_id' => $id, 'occurred_at' => $when]);
            }
        }

        // Step 5. Record shortages and problems, then update the prescription.
        foreach ($lines as $id => $line) {
            $left = $line['owed'] - $byLine[$id];
            if ($left > 0 && usable_stock($place, (int) $line['medicine_id']) === 0) {
                insert('unmet_requests', ['handover_id' => $handover, 'line_id' => $id, 'location_id' => $place, 'quantity' => $left, 'created_at' => $when]);
            }
        }
        foreach ($flags as [$kind, $batchId, $detail]) {
            insert('review_items', ['kind' => $kind, 'location_id' => $place, 'batch_id' => $batchId, 'detail' => mb_substr($detail, 0, 300), 'created_at' => now()]);
        }
        refresh_prescription_status($prescriptionId);
        audit($user, 'Dispense', $prescription['number'], array_sum($byLine) . ' units' . ($offline ? ' (entered offline)' : ''));
        return ['id' => $handover, 'created' => true];
    });
}

function close_prescription(array $user, int $id, string $reason): void
{
    transaction(function () use ($user, $id, $reason) {
        require_dispenser($user);
        $reason = text($reason, 'Reason');
        $row = one('SELECT * FROM prescriptions WHERE id = ? FOR UPDATE', [$id]);
        if (!$row || $row['status'] !== 'OPEN') {
            throw new RuleError('This prescription is not open.');
        }
        if ($row['location_id'] != $user['location_id'] && $user['role'] !== 'PHARMACIST') {
            throw new NotAllowed('This prescription belongs to another location.');
        }
        update('prescriptions', $id, ['status' => 'CLOSED']);
        audit($user, 'Close prescription', $row['number'], $reason);
    });
}

function dispensing_record(int $id): array
{
    $row = one('SELECT d.*, h.location_id, h.prescription_id, p.number AS prescription_number,
                  (SELECT id FROM stock_movements s WHERE s.dispensing_id = d.id AND s.reverses_id IS NOT NULL) AS reversal_id,
                  (SELECT id FROM stock_movements s WHERE s.dispensing_id = d.id AND s.reverses_id IS NULL) AS movement_id
                FROM dispensings d JOIN handovers h ON h.id = d.handover_id JOIN prescriptions p ON p.id = h.prescription_id
                WHERE d.id = ?', [$id]);
    if (!$row) {
        throw new RuleError('This dispensing record was not found.');
    }
    return $row;
}

/** Record medicine a patient brought back. Usable stock does not change. */
function patient_return(array $user, int $dispensingId, $quantity, string $reason): int
{
    return transaction(function () use ($user, $dispensingId, $quantity, $reason) {
        require_dispenser($user);
        $row = dispensing_record($dispensingId);
        require_location($user, (int) $row['location_id']);
        lock_location((int) $row['location_id']);
        $row = dispensing_record($dispensingId);
        $quantity = whole($quantity);
        $reason = text($reason, 'Reason');
        if ($row['reversal_id']) {
            throw new RuleError('This entry was reversed, so nothing can be returned against it.');
        }
        $already = (int) val('SELECT COALESCE(SUM(quantity), 0) FROM patient_returns WHERE dispensing_id = ?', [$dispensingId]);
        if ($quantity + $already > $row['quantity']) {
            throw new RuleError('The patient cannot return more than was given.');
        }
        $id = insert('patient_returns', ['dispensing_id' => $dispensingId, 'quantity' => $quantity, 'reason' => $reason, 'user_id' => $user['id'], 'created_at' => now()]);
        audit($user, 'Patient return', $row['prescription_number'], "$quantity quarantined. $reason");
        return $id;
    });
}

// ------------------------------------------- corrections, counts and losses

/** Undo a wrong entry by adding an equal and opposite entry. */
function reverse_movement(array $user, int $movementId, string $reason): int
{
    return transaction(function () use ($user, $movementId, $reason) {
        require_role($user, ['PHARMACIST']);
        $reason = text($reason, 'Reason');
        $row = one('SELECT * FROM stock_movements WHERE id = ?', [$movementId]);
        if (!$row || !in_array($row['kind'], ['RECEIPT', 'OPENING', 'DISPENSE'], true)) {
            throw new RuleError('Use the voucher, count or loss screens to correct this kind of entry.');
        }
        if ($row['reverses_id']) {
            throw new RuleError('A reversal cannot be reversed. Make a new entry.');
        }
        if ($row['user_id'] == $user['id']) {
            throw new NotAllowed('You cannot reverse your own entry. Another pharmacist must do it.');
        }
        lock_location((int) $row['location_id']);
        if (val('SELECT id FROM stock_movements WHERE reverses_id = ?', [$movementId])) {
            throw new RuleError('This entry has already been reversed.');
        }
        if ($row['quantity'] > 0 && balance((int) $row['location_id'], (int) $row['batch_id']) < $row['quantity']) {
            throw new RuleError('Some of this stock has already been used, so the receipt cannot be reversed. Count the batch.');
        }
        if ($row['dispensing_id'] && val('SELECT id FROM patient_returns WHERE dispensing_id = ? LIMIT 1', [$row['dispensing_id']])) {
            throw new RuleError('The patient has returned some of this medicine, so the entry cannot be reversed.');
        }
        $id = post_movement((int) $row['location_id'], ['id' => $row['batch_id'], 'medicine_id' => $row['medicine_id']], $row['kind'],
            -$row['quantity'], $row['reference'], $user, ['reverses_id' => $movementId, 'dispensing_id' => $row['dispensing_id'], 'reason' => $reason]);
        if ($row['dispensing_id']) {
            refresh_prescription_status((int) dispensing_record((int) $row['dispensing_id'])['prescription_id']);
        }
        audit($user, 'Reverse entry', $row['reference'], "Quantity {$row['quantity']}. $reason");
        return $id;
    });
}

function begin_adjustment(array $user, int $batchId): array
{
    require_role($user, [...COUNTER_ROLES, 'STORES']);
    if (!$user['location_id']) {
        throw new NotAllowed('Your account has no location.');
    }
    lock_location((int) $user['location_id']);
    $batch = batch($batchId);
    if (val("SELECT id FROM adjustments WHERE location_id = ? AND batch_id = ? AND status = 'PENDING'", [$user['location_id'], $batchId])) {
        throw new RuleError('A count or loss for this batch is waiting for approval. Finish that first.');
    }
    return $batch;
}

function record_count(array $user, int $batchId, $counted, string $reason = 'Physical count', ?string $when = null): int
{
    return transaction(function () use ($user, $batchId, $counted, $reason, $when) {
        $batch = begin_adjustment($user, $batchId);
        $counted = whole($counted, 'Quantity counted', 0);
        $system = balance((int) $user['location_id'], $batchId);
        $number = next_number('CNT');
        $id = insert('adjustments', [
            'number' => $number, 'kind' => 'COUNT', 'location_id' => $user['location_id'], 'batch_id' => $batchId,
            'system_quantity' => $system, 'counted' => $counted, 'quantity' => $counted - $system, 'reason' => text($reason, 'Reason'),
            'status' => $counted === $system ? 'MATCHED' : 'PENDING', 'requested_by' => $user['id'], 'requested_at' => $when ?? now(),
        ]);
        if ($counted === $system) {
            q("UPDATE review_items SET resolved_by = ?, resolved_at = ?, note = ? WHERE kind = 'NEGATIVE' AND location_id = ? AND batch_id = ? AND resolved_at IS NULL",
                [$user['id'], now(), "Count $number matches the system", $user['location_id'], $batchId]);
        }
        audit($user, 'Count stock', $number, "{$batch['label']}, batch {$batch['number']}: system $system, counted $counted");
        return $id;
    });
}

function record_loss(array $user, int $batchId, $quantity, string $reason, ?string $when = null): int
{
    return transaction(function () use ($user, $batchId, $quantity, $reason, $when) {
        $batch = begin_adjustment($user, $batchId);
        $quantity = whole($quantity);
        $reason = text($reason, 'Reason');
        $system = balance((int) $user['location_id'], $batchId);
        if ($quantity > $system) {
            throw new RuleError("Only $system of this batch is recorded here.");
        }
        $number = next_number('ADJ');
        $id = insert('adjustments', [
            'number' => $number, 'kind' => 'LOSS', 'location_id' => $user['location_id'], 'batch_id' => $batchId,
            'system_quantity' => $system, 'quantity' => -$quantity, 'reason' => $reason, 'requested_by' => $user['id'], 'requested_at' => $when ?? now(),
        ]);
        audit($user, 'Report loss', $number, "$quantity x {$batch['label']}, batch {$batch['number']}. $reason");
        return $id;
    });
}

function decide_adjustment(array $user, int $id, bool $approve, string $note = ''): void
{
    transaction(function () use ($user, $id, $approve, $note) {
        require_role($user, ['PHARMACIST']);
        $row = one('SELECT * FROM adjustments WHERE id = ? FOR UPDATE', [$id]);
        if (!$row || $row['status'] !== 'PENDING') {
            throw new RuleError('This has already been decided.');
        }
        if ($row['requested_by'] == $user['id']) {
            throw new NotAllowed('You cannot approve your own count or loss.');
        }
        $note = $approve ? optional($note, 'Note') : text($note, 'Reason');
        if ($approve) {
            lock_location((int) $row['location_id']);
            // The difference found at the count still applies if stock has moved
            // since, because the later movements are already in the ledger.
            if (balance((int) $row['location_id'], (int) $row['batch_id']) + $row['quantity'] < 0) {
                throw new RuleError('Stock has moved since this was entered. Reject it and count again.');
            }
            post_movement((int) $row['location_id'], batch((int) $row['batch_id']), $row['kind'], (int) $row['quantity'], $row['number'], $user,
                ['reason' => $row['reason'], 'occurred_at' => $row['requested_at']]);
            if ($row['kind'] === 'COUNT') {
                q("UPDATE review_items SET resolved_by = ?, resolved_at = ?, note = ? WHERE kind = 'NEGATIVE' AND location_id = ? AND batch_id = ? AND resolved_at IS NULL",
                    [$user['id'], now(), "Corrected by count {$row['number']}", $row['location_id'], $row['batch_id']]);
            }
        }
        update('adjustments', $id, ['status' => $approve ? 'APPROVED' : 'REJECTED', 'decided_by' => $user['id'], 'decided_at' => now(), 'decision_note' => $note]);
        audit($user, $approve ? 'Approve adjustment' : 'Reject adjustment', $row['number'], $note);
    });
}

function set_batch_blocked(array $user, int $batchId, bool $blocked, string $reason): void
{
    transaction(function () use ($user, $batchId, $blocked, $reason) {
        require_role($user, ['PHARMACIST']);
        $reason = text($reason, 'Reason', 200);
        $batch = batch($batchId);
        update('batches', $batchId, ['status' => $blocked ? 'BLOCKED' : 'USABLE', 'block_reason' => $blocked ? $reason : '']);
        audit($user, $blocked ? 'Block batch' : 'Unblock batch', $batch['number'], $reason);
    });
}

function resolve_review(array $user, int $id, string $note): void
{
    transaction(function () use ($user, $id, $note) {
        require_role($user, ['PHARMACIST']);
        $row = one('SELECT * FROM review_items WHERE id = ? FOR UPDATE', [$id]);
        if (!$row || $row['resolved_at']) {
            throw new RuleError('This has already been resolved.');
        }
        if ($row['kind'] === 'NEGATIVE' && balance((int) $row['location_id'], (int) $row['batch_id']) < 0) {
            throw new RuleError('The balance is still below zero. Count this batch and approve the count first.');
        }
        $note = text($note, 'Explanation');
        update('review_items', $id, ['resolved_by' => $user['id'], 'resolved_at' => now(), 'note' => $note]);
        audit($user, 'Resolve review item', (string) $id, $note);
    });
}

// ------------------------------------------------------------ offline entries

/**
 * Save one dispensing entry made while the network was down. Sending the same
 * entry twice is safe because its reference can be stored only once.
 */
function post_offline_entry(array $user, $entry): array
{
    return transaction(function () use ($user, $entry) {
        require_dispenser($user);
        $damaged = new RuleError('The saved entry is incomplete. Keep it on the device and show it to a pharmacist.');
        if (!is_array($entry) || !is_uuid($entry['ref'] ?? null) || !is_array($entry['items'] ?? null) || !$entry['items']
            || !is_array($entry['patient'] ?? null) || !is_string($entry['captured_at'] ?? null)) {
            throw $damaged;
        }
        if (($entry['user'] ?? '') !== $user['username']) {
            throw new NotAllowed('This entry was made by another user. That person must sign in to send it.');
        }
        if (($entry['location'] ?? 0) != $user['location_id']) {
            throw new NotAllowed('This entry was made at another location.');
        }
        lock_location((int) $user['location_id']);
        $existing = one('SELECT * FROM handovers WHERE client_ref = ?', [$entry['ref']]);
        if ($existing) {
            if ($existing['user_id'] != $user['id']) {
                throw new NotAllowed('This entry belongs to another user.');
            }
            return ['id' => (int) $existing['id'], 'created' => false];
        }
        $time = strtotime($entry['captured_at']);
        if (!$time) {
            throw $damaged;
        }
        if ($time > time() + 600) {
            throw new RuleError('The device clock is ahead. Show this entry to a pharmacist.');
        }
        $time = min($time, time());

        $who = $entry['patient'];
        if (!empty($who['id'])) {
            $patientId = (int) val('SELECT id FROM patients WHERE id = ?', [(int) $who['id']]);
            if (!$patientId) {
                throw $damaged;
            }
        } else {
            if (!is_uuid($who['ref'] ?? null)) {
                throw $damaged;
            }
            $patientId = register_patient($user, $who['name'] ?? '', $who['sex'] ?? '', $who['birth_year'] ?? '', '', $who['ref']);
        }
        foreach ($entry['items'] as $item) {
            if (!is_array($item) || !isset($item['medicine'], $item['prescribed']) || !is_array($item['batches'] ?? null)) {
                throw $damaged;
            }
        }
        if (!empty($entry['prescription'])) {
            $prescriptionId = (int) val('SELECT id FROM prescriptions WHERE id = ? AND patient_id = ?', [(int) $entry['prescription'], $patientId]);
            if (!$prescriptionId) {
                throw $damaged;
            }
        } else {
            $lines = array_map(fn($i) => ['medicine' => $i['medicine'], 'quantity' => $i['prescribed'], 'instructions' => $i['instructions'] ?? ''], $entry['items']);
            $prescriptionId = create_prescription($user, $patientId, $entry['prescriber'] ?? '', $lines, date('Y-m-d', $time), true);
        }
        $lineOf = array_column(prescription_lines($prescriptionId), 'id', 'medicine_id');
        $items = [];
        foreach ($entry['items'] as $item) {
            foreach ($item['batches'] as $part) {
                if (!isset($lineOf[$item['medicine']], $part['batch'], $part['quantity'])) {
                    throw $damaged;
                }
                $items[] = ['line' => $lineOf[$item['medicine']], 'batch' => $part['batch'], 'quantity' => $part['quantity']];
            }
        }
        return dispense($user, $prescriptionId, $items, [
            'client_ref' => $entry['ref'], 'collected_by' => $entry['collected_by'] ?? '', 'guardian_name' => $entry['guardian_name'] ?? '',
            'label_checked' => $entry['label_checked'] ?? false, 'instructions_given' => $entry['instructions_given'] ?? false,
            'occurred_at' => date('Y-m-d H:i:s', $time), 'offline' => true,
        ]);
    });
}

// ------------------------------------------------- medicines, places and users

function save_medicine(array $user, ?int $id, array $form): int
{
    require_role($user, ['PHARMACIST']);
    $months = str_replace(',', '.', trim((string) ($form['min_months'] ?? '')));
    if (!preg_match('/^\d{1,2}(\.\d)?$/', $months)) {
        throw new RuleError('Minimum months must be a number such as 1 or 1.5.');
    }
    $data = [
        'code' => mb_strtoupper(text($form['code'] ?? '', 'Code', 20)), 'name' => text($form['name'] ?? '', 'Name', 120),
        'strength' => optional($form['strength'] ?? '', 'Strength', 40), 'form' => text($form['form'] ?? '', 'Form', 40),
        'unit' => text($form['unit'] ?? '', 'Unit of issue', 20), 'reorder_level' => whole($form['reorder_level'] ?? 0, 'Reorder level', 0),
        'min_months' => $months, 'is_active' => empty($form['is_active']) ? 0 : 1,
    ];
    return save_record($user, 'medicines', $id, $data, 'medicine', medicine_label($data));
}

function save_location(array $user, ?int $id, array $form): int
{
    require_role($user, ['ADMIN']);
    $kind = $form['kind'] ?? '';
    if (!in_array($kind, ['STORE', 'DISPENSARY', 'WARD', 'FACILITY'], true)) {
        throw new RuleError('Choose the type of location.');
    }
    if ($kind === 'STORE' && val("SELECT id FROM locations WHERE kind = 'STORE' AND id <> ?", [$id ?? 0])) {
        throw new RuleError('There can be only one main store.');
    }
    if ($id) {
        $old = one('SELECT * FROM locations WHERE id = ?', [$id]);
        if ($old && $old['kind'] !== $kind && val('SELECT id FROM stock_movements WHERE location_id = ? LIMIT 1', [$id])) {
            throw new RuleError('This location has stock records, so its type cannot change.');
        }
    }
    $data = ['code' => mb_strtoupper(text($form['code'] ?? '', 'Code', 12)), 'name' => text($form['name'] ?? '', 'Name', 100),
        'kind' => $kind, 'is_active' => empty($form['is_active']) ? 0 : 1];
    return save_record($user, 'locations', $id, $data, 'location', $data['name']);
}

function save_record(array $user, string $table, ?int $id, array $data, string $label, string $target): int
{
    try {
        return transaction(function () use ($user, $table, $id, $data, $label, $target) {
            if ($id) {
                update($table, $id, $data);
            } else {
                $id = insert($table, $data);
            }
            audit($user, "Save $label", $target);
            return $id;
        });
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? 0) === 1062) {
            throw new RuleError("Another $label already uses this code or name.");
        }
        throw $error;
    }
}

function check_password_rules(string $password, string $username): void
{
    if (mb_strlen($password) < MIN_PASSWORD) {
        throw new RuleError('Use a password of at least ' . MIN_PASSWORD . ' characters.');
    }
    if (stripos($password, $username) !== false) {
        throw new RuleError('The password must not contain the username.');
    }
    if (ctype_digit($password) || count(array_unique(mb_str_split($password))) < 5) {
        throw new RuleError('This password is too easy to guess. Mix letters, numbers or words.');
    }
}

function save_user(array $admin, ?int $id, array $form): int
{
    require_role($admin, ['ADMIN']);
    $roles = ['PHARMACIST', 'STORES', 'DISPENSER', 'NURSE', 'RECEIVER', 'MANAGER', 'ADMIN'];
    $role = $form['role'] ?? '';
    if (!in_array($role, $roles, true)) {
        throw new RuleError('Choose a role.');
    }
    $username = mb_strtolower(text($form['username'] ?? '', 'Username', 40));
    if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) {
        throw new RuleError('Use 3 or more letters, numbers, dots or dashes for the username.');
    }
    $place = !empty($form['location_id']) ? one('SELECT * FROM locations WHERE id = ?', [(int) $form['location_id']]) : null;
    if (in_array($role, ['STORES', 'DISPENSER', 'NURSE', 'RECEIVER'], true) && !$place) {
        throw new RuleError('This role needs a location.');
    }
    if ($role === 'STORES' && $place['kind'] !== 'STORE') {
        throw new RuleError('A stores officer must work in the main store.');
    }
    if (in_array($role, ['PHARMACIST', 'DISPENSER', 'NURSE', 'RECEIVER'], true) && $place && $place['kind'] === 'STORE') {
        throw new RuleError('Choose a dispensary, ward or linked facility for this role.');
    }
    if ($id === (int) $admin['id'] && ($role !== 'ADMIN' || empty($form['is_active']))) {
        throw new RuleError('You cannot remove your own administrator access.');
    }
    $data = ['username' => $username, 'full_name' => text($form['full_name'] ?? '', 'Full name', 100), 'role' => $role,
        'location_id' => $place['id'] ?? null, 'is_active' => empty($form['is_active']) ? 0 : 1];
    $password = (string) ($form['password'] ?? '');
    if ($password !== '' || !$id) {
        check_password_rules($password, $username);
        $data += ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 1, 'failed_logins' => 0, 'locked_until' => null];
    }
    return save_record($admin, 'users', $id, $data, 'user', $username);
}

function change_password(array $user, string $current, string $new, string $repeat): void
{
    if (!password_verify($current, $user['password_hash'])) {
        throw new RuleError('The current password is wrong.');
    }
    if ($new !== $repeat) {
        throw new RuleError('The two new passwords do not match.');
    }
    if ($new === $current) {
        throw new RuleError('Choose a password that is different from the current one.');
    }
    check_password_rules($new, $user['username']);
    transaction(function () use ($user, $new) {
        update('users', (int) $user['id'], ['password_hash' => password_hash($new, PASSWORD_DEFAULT), 'must_change_password' => 0]);
        audit($user, 'Change password', $user['username']);
    });
}

/** Returns the user, or null. Five wrong passwords lock the account for a while. */
function check_login(string $username, string $password): ?array
{
    $row = one('SELECT * FROM users WHERE username = ?', [mb_strtolower(trim($username))]);
    if (!$row) {
        password_verify($password, '$2y$10$X79E.z6A6c9ClKBmeYxP/ufhMvhLrvxm2mDT71jwxeCS01WT.4Nqe'); // same delay for unknown names
        return null;
    }
    if ($row['locked_until'] && $row['locked_until'] > now()) {
        throw new RuleError('Too many wrong passwords. Try again in ' . LOCK_MINUTES . ' minutes or ask the administrator.');
    }
    if (!$row['is_active'] || !password_verify($password, $row['password_hash'])) {
        q('UPDATE users SET failed_logins = failed_logins + 1 WHERE id = ?', [$row['id']]);
        if (val('SELECT failed_logins FROM users WHERE id = ?', [$row['id']]) >= LOGIN_ATTEMPTS) {
            q('UPDATE users SET failed_logins = 0, locked_until = ? WHERE id = ?', [date('Y-m-d H:i:s', time() + LOCK_MINUTES * 60), $row['id']]);
            audit($row, 'Account locked', $row['username']);
        }
        audit($row, 'Failed sign-in', $row['username']);
        return null;
    }
    q('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?', [$row['id']]);
    audit($row, 'Sign in', $row['username']);
    return load_user((int) $row['id']);
}
