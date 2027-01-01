<?php
// Figures shown on screens and reports. Nothing in this file changes stock.

require_once __DIR__ . '/services.php';

const MOVEMENT_NAMES = [
    'OPENING' => 'Opening stock', 'RECEIPT' => 'Received from supplier', 'ISSUE' => 'Issued on RIV',
    'TRANSFER_IN' => 'Received on RIV', 'DISPENSE' => 'Dispensed to patient', 'RETURN_OUT' => 'Returned to main store',
    'RETURN_IN' => 'Return received', 'LOSS' => 'Loss or damage', 'COUNT' => 'Count adjustment',
];

/** Two dates become a range that includes the whole of the last day. */
function period(string $start, string $end): array
{
    return ["$start 00:00:00", date('Y-m-d 00:00:00', strtotime("$end +1 day"))];
}

/** Adds "AND column = ?" when a filter is set. */
function filter(string $column, ?int $value, array &$params): string
{
    if (!$value) {
        return '';
    }
    $params[] = $value;
    return " AND $column = ?";
}

function with_labels(array $rows): array
{
    foreach ($rows as &$row) {
        $row['label'] = medicine_label($row);
    }
    return $rows;
}

function stock_on_hand(?int $locationId = null, ?int $medicineId = null): array
{
    $params = [];
    $where = filter('s.location_id', $locationId, $params) . filter('s.medicine_id', $medicineId, $params);
    return with_labels(all("SELECT l.name AS location, l.id AS location_id, m.id AS medicine_id, m.name, m.strength, m.form, m.unit,
            b.id AS batch_id, b.number, b.expiry_date, b.status, SUM(s.quantity) AS quantity
        FROM stock_movements s JOIN locations l ON l.id = s.location_id JOIN batches b ON b.id = s.batch_id
        JOIN medicines m ON m.id = s.medicine_id WHERE 1 = 1 $where
        GROUP BY l.id, b.id HAVING quantity <> 0 ORDER BY l.name, m.name, m.strength, b.expiry_date", $params));
}

/** The electronic version of the paper stock card, with a running balance. */
function stock_card(int $locationId, int $medicineId, string $start, string $end): array
{
    [$from, $to] = period($start, $end);
    $opening = (int) val('SELECT COALESCE(SUM(quantity), 0) FROM stock_movements WHERE location_id = ? AND medicine_id = ? AND occurred_at < ?',
        [$locationId, $medicineId, $from]);
    $rows = all('SELECT s.*, b.number AS batch_number, u.full_name, r.id AS reversal_id, d.handover_id, h.prescription_id
        FROM stock_movements s JOIN batches b ON b.id = s.batch_id JOIN users u ON u.id = s.user_id
        LEFT JOIN stock_movements r ON r.reverses_id = s.id
        LEFT JOIN dispensings d ON d.id = s.dispensing_id LEFT JOIN handovers h ON h.id = d.handover_id
        WHERE s.location_id = ? AND s.medicine_id = ? AND s.occurred_at >= ? AND s.occurred_at < ? ORDER BY s.occurred_at, s.id',
        [$locationId, $medicineId, $from, $to]);
    $balance = $opening;
    foreach ($rows as &$row) {
        $row['balance'] = $balance += $row['quantity'];
    }
    return ['opening' => $opening, 'rows' => $rows, 'closing' => $balance];
}

/**
 * Compare what each location received with what it can explain.
 *
 * unexplained = opening + received - issued - dispensed - returned - losses - on hand
 *
 * "On hand" is the physical count where one was made. Where nothing was
 * counted, the book balance is used, so no difference can appear. Those rows
 * are marked "Not counted" because a zero there does not prove anything.
 */
function reconciliation(string $start, string $end, ?int $locationId = null, ?int $medicineId = null): array
{
    [$from, $to] = period($start, $end);
    $params = [$from, $from, $from, $from, $from, $from, $to];
    $where = filter('s.location_id', $locationId, $params) . filter('s.medicine_id', $medicineId, $params);
    $rows = with_labels(all("SELECT s.location_id, s.medicine_id, l.name AS location, m.name, m.strength, m.form, m.unit,
            SUM(IF(s.occurred_at < ?, s.quantity, 0)) AS opening,
            SUM(IF(s.occurred_at >= ? AND s.kind IN ('OPENING','RECEIPT','TRANSFER_IN','RETURN_IN'), s.quantity, 0)) AS received,
            -SUM(IF(s.occurred_at >= ? AND s.kind = 'ISSUE', s.quantity, 0)) AS issued,
            -SUM(IF(s.occurred_at >= ? AND s.kind = 'DISPENSE', s.quantity, 0)) AS dispensed,
            -SUM(IF(s.occurred_at >= ? AND s.kind = 'RETURN_OUT', s.quantity, 0)) AS returned,
            -SUM(IF(s.occurred_at >= ? AND s.kind = 'LOSS', s.quantity, 0)) AS losses
        FROM stock_movements s JOIN locations l ON l.id = s.location_id JOIN medicines m ON m.id = s.medicine_id
        WHERE s.occurred_at < ? $where GROUP BY s.location_id, s.medicine_id ORDER BY l.name, m.name, m.strength", $params));

    $params = [$from, $to];
    $where = filter('a.location_id', $locationId, $params) . filter('b.medicine_id', $medicineId, $params);
    $counts = [];
    foreach (all("SELECT a.location_id, b.medicine_id, -SUM(a.quantity) AS unexplained, COUNT(DISTINCT a.batch_id) AS counted,
                    SUM(a.status = 'PENDING') AS pending
                  FROM adjustments a JOIN batches b ON b.id = a.batch_id
                  WHERE a.kind = 'COUNT' AND a.status <> 'REJECTED' AND a.requested_at >= ? AND a.requested_at < ? $where
                  GROUP BY a.location_id, b.medicine_id", $params) as $c) {
        $counts["{$c['location_id']}-{$c['medicine_id']}"] = $c;
    }
    // Batches still in stock that nobody counted during the period.
    $uncounted = [];
    foreach (all("SELECT t.location_id, t.medicine_id, COUNT(*) AS n FROM
                    (SELECT location_id, medicine_id, batch_id FROM stock_movements WHERE occurred_at < ?
                     GROUP BY location_id, medicine_id, batch_id HAVING SUM(quantity) <> 0) t
                  WHERE NOT EXISTS (SELECT 1 FROM adjustments a WHERE a.kind = 'COUNT' AND a.status <> 'REJECTED' AND a.location_id = t.location_id
                     AND a.batch_id = t.batch_id AND a.requested_at >= ? AND a.requested_at < ?)
                  GROUP BY t.location_id, t.medicine_id", [$to, $from, $to]) as $u) {
        $uncounted["{$u['location_id']}-{$u['medicine_id']}"] = $u['n'];
    }
    $result = [];
    foreach ($rows as $row) {
        $key = "{$row['location_id']}-{$row['medicine_id']}";
        $count = $counts[$key] ?? null;
        $row['unexplained'] = (int) ($count['unexplained'] ?? 0);
        $row['on_hand'] = $row['opening'] + $row['received'] - $row['issued'] - $row['dispensed'] - $row['returned'] - $row['losses'] - $row['unexplained'];
        $row['count_state'] = !$count ? 'Not counted' : (isset($uncounted[$key]) ? 'Part counted' : 'Counted');
        $row['pending'] = (int) ($count['pending'] ?? 0);
        if ($count || $row['opening'] || $row['received'] || $row['issued'] || $row['dispensed'] || $row['returned'] || $row['losses']) {
            $result[] = $row;
        }
    }
    return $result;
}

/** Number of days in the range on which the balance was above zero. */
function days_in_stock(array $moves, int $from, int $to): float
{
    $balance = 0;
    $seconds = 0;
    $cursor = $from;
    foreach ($moves as [$time, $quantity]) {
        if ($time >= $from) {
            $seconds += $balance > 0 ? $time - $cursor : 0;
            $cursor = $time;
        }
        $balance += $quantity;
    }
    $seconds += $balance > 0 ? $to - $cursor : 0;
    return $seconds / 86400;
}

/**
 * Average monthly consumption, from quantities given to patients. Days without
 * stock are left out so that a stock-out does not look like low demand.
 * For the main store, consumption is that of every location together.
 */
function consumption(?array $location = null): array
{
    $to = time();
    $from = $to - CONSUMPTION_DAYS * 86400;
    $network = !$location || $location['kind'] === 'STORE';
    $params = [now()];
    $where = $network ? '' : filter('location_id', (int) $location['id'], $params);
    $moves = $given = $first = [];
    foreach (all("SELECT medicine_id, kind, quantity, occurred_at FROM stock_movements WHERE occurred_at <= ? $where ORDER BY occurred_at, id", $params) as $m) {
        $time = strtotime($m['occurred_at']);
        $id = $m['medicine_id'];
        $first[$id] ??= $time;
        $moves[$id][] = [$time, $m['quantity']];
        if ($m['kind'] === 'DISPENSE' && $time >= $from) {
            $given[$id] = ($given[$id] ?? 0) - $m['quantity'];
        }
    }
    $params = [today()];
    $where = filter('s.location_id', $location ? (int) $location['id'] : null, $params);
    $usable = array_column(all("SELECT s.medicine_id, SUM(s.quantity) AS total FROM stock_movements s JOIN batches b ON b.id = s.batch_id
        WHERE b.status = 'USABLE' AND b.expiry_date > ? $where GROUP BY s.medicine_id", $params), 'total', 'medicine_id');

    $result = [];
    foreach (with_labels(all('SELECT * FROM medicines WHERE is_active = 1 ORDER BY name, strength')) as $m) {
        $id = $m['id'];
        if (empty($moves[$id])) {
            continue;
        }
        $days = days_in_stock($moves[$id], max($from, $first[$id]), $to);
        // Less than a week of history says too little to project a month.
        $monthly = $days >= 7 ? ($given[$id] ?? 0) / $days * 30 : null;
        $stock = (int) ($usable[$id] ?? 0);
        $months = $monthly ? $stock / $monthly : null;
        $low = $stock <= 0 || ($months !== null && $months < (float) $m['min_months']) || ($network && $stock <= $m['reorder_level']);
        $target = (int) ceil(($monthly ?? 0) * $m['min_months'] * 2);
        $result[] = $m + [
            'given' => $given[$id] ?? 0, 'days' => (int) round($days), 'stock' => $stock, 'low' => $low,
            'monthly' => $monthly === null ? null : (int) round($monthly), 'months' => $months === null ? null : round($months, 1),
            'suggested' => $low ? max($target - $stock, 0) : 0,
        ];
    }
    return $result;
}

function expiring(?int $locationId = null, int $days = EXPIRY_WARNING_DAYS): array
{
    $limit = date('Y-m-d', strtotime("+$days days"));
    $rows = array_filter(stock_on_hand($locationId), fn($r) => $r['quantity'] > 0 && $r['expiry_date'] <= $limit);
    foreach ($rows as &$row) {
        $row['days_left'] = (int) round((strtotime($row['expiry_date']) - strtotime(today())) / 86400);
    }
    unset($row);
    usort($rows, fn($a, $b) => $a['expiry_date'] <=> $b['expiry_date']);
    return $rows;
}

function dispensing_summary(string $start, string $end, ?int $locationId = null): array
{
    $params = period($start, $end);
    $where = filter('s.location_id', $locationId, $params);
    return with_labels(all("SELECT l.name AS location, m.name, m.strength, m.form, m.unit, -SUM(s.quantity) AS quantity,
            COUNT(DISTINCT p.patient_id) AS patients
        FROM stock_movements s JOIN dispensings d ON d.id = s.dispensing_id JOIN handovers h ON h.id = d.handover_id
        JOIN prescriptions p ON p.id = h.prescription_id JOIN locations l ON l.id = s.location_id JOIN medicines m ON m.id = s.medicine_id
        WHERE s.kind = 'DISPENSE' AND s.occurred_at >= ? AND s.occurred_at < ? $where
          AND NOT EXISTS (SELECT 1 FROM stock_movements r WHERE r.dispensing_id = d.id AND r.reverses_id IS NOT NULL)
        GROUP BY l.id, m.id ORDER BY l.name, m.name, m.strength", $params));
}

/** Every quantity given, one row for each patient, medicine and batch. */
function dispensing_register(string $start, string $end, ?int $locationId = null, ?int $batchId = null, ?int $patientId = null): array
{
    $params = period($start, $end);
    $where = filter('h.location_id', $locationId, $params) . filter('d.batch_id', $batchId, $params) . filter('p.patient_id', $patientId, $params);
    return with_labels(all("SELECT d.id, d.quantity, h.occurred_at, h.collected_by, h.guardian_name, h.was_offline, h.prescription_id, h.id AS handover_id,
            l.name AS location, u.full_name AS dispenser, pt.id AS patient_id, pt.number AS patient_number, pt.name AS patient_name,
            p.number AS prescription_number, b.id AS batch_id, b.number AS batch_number, m.name, m.strength, m.form, m.unit,
            (SELECT COUNT(*) FROM stock_movements s WHERE s.dispensing_id = d.id AND s.reverses_id IS NOT NULL) AS reversed,
            (SELECT COALESCE(SUM(r.quantity), 0) FROM patient_returns r WHERE r.dispensing_id = d.id) AS brought_back
        FROM dispensings d JOIN handovers h ON h.id = d.handover_id JOIN prescriptions p ON p.id = h.prescription_id
        JOIN patients pt ON pt.id = p.patient_id JOIN locations l ON l.id = h.location_id JOIN users u ON u.id = h.user_id
        JOIN batches b ON b.id = d.batch_id JOIN medicines m ON m.id = b.medicine_id
        WHERE h.occurred_at >= ? AND h.occurred_at < ? $where ORDER BY h.occurred_at, d.id", $params));
}

/** Issued, received and outstanding quantities on vouchers. */
function distribution(string $start, string $end, ?int $locationId = null): array
{
    $params = period($start, $end);
    $where = filter('v.destination_id', $locationId, $params);
    $rows = with_labels(all("SELECT v.id AS voucher_id, v.number, v.status, v.issued_at, l.name AS location, b.number AS batch_number,
            m.name, m.strength, m.form, m.unit, a.issued, a.received, a.resolved
        FROM voucher_allocations a JOIN voucher_lines vl ON vl.id = a.line_id JOIN vouchers v ON v.id = vl.voucher_id
        JOIN locations l ON l.id = v.destination_id JOIN batches b ON b.id = a.batch_id JOIN medicines m ON m.id = b.medicine_id
        WHERE v.kind = 'RIV' AND v.issued_at >= ? AND v.issued_at < ? $where ORDER BY v.issued_at, a.id", $params));
    foreach ($rows as &$row) {
        $row['outstanding'] = outstanding($row);
    }
    return $rows;
}

function stockouts(string $start, string $end, ?int $locationId = null): array
{
    $params = period($start, $end);
    $where = filter('x.location_id', $locationId, $params);
    return with_labels(all("SELECT l.name AS location, m.name, m.strength, m.form, m.unit, COUNT(*) AS requests, SUM(x.quantity) AS quantity
        FROM unmet_requests x JOIN locations l ON l.id = x.location_id JOIN prescription_lines pl ON pl.id = x.line_id
        JOIN medicines m ON m.id = pl.medicine_id WHERE x.created_at >= ? AND x.created_at < ? $where
        GROUP BY l.id, m.id ORDER BY requests DESC, m.name", $params));
}

/** Follow one batch from the supplier to every location and patient. */
function trace_batch(int $batchId): array
{
    $places = all("SELECT l.name AS location, l.kind,
            SUM(IF(s.kind IN ('OPENING','RECEIPT','TRANSFER_IN','RETURN_IN'), s.quantity, 0)) AS received,
            SUM(IF(s.kind IN ('OPENING','RECEIPT'), s.quantity, 0)) AS supplied,
            -SUM(IF(s.kind = 'ISSUE', s.quantity, 0)) AS issued, -SUM(IF(s.kind = 'RETURN_OUT', s.quantity, 0)) AS returned,
            -SUM(IF(s.kind = 'DISPENSE', s.quantity, 0)) AS dispensed, -SUM(IF(s.kind = 'LOSS', s.quantity, 0)) AS losses,
            SUM(IF(s.kind = 'COUNT', s.quantity, 0)) AS counts, SUM(s.quantity) AS balance
        FROM stock_movements s JOIN locations l ON l.id = s.location_id WHERE s.batch_id = ?
        GROUP BY l.id ORDER BY l.kind <> 'STORE', l.name", [$batchId]);
    $sum = fn(string $column) => (int) array_sum(array_column($places, $column));
    $transit = $review = 0;
    foreach (all('SELECT a.*, v.status FROM voucher_allocations a JOIN voucher_lines vl ON vl.id = a.line_id JOIN vouchers v ON v.id = vl.voucher_id WHERE a.batch_id = ?', [$batchId]) as $a) {
        if ($a['status'] === 'TRANSIT') {
            $transit += outstanding($a);
        } elseif ($a['status'] === 'DISCREPANCY') {
            $review += outstanding($a);
        }
    }
    $lost = (int) val("SELECT COALESCE(SUM(r.quantity), 0) FROM discrepancy_resolutions r JOIN voucher_allocations a ON a.id = r.allocation_id
                       WHERE a.batch_id = ? AND r.outcome = 'LOST'", [$batchId]);
    $totals = ['supplied' => $sum('supplied'), 'on_hand' => $sum('balance'), 'dispensed' => $sum('dispensed'),
        'losses' => $sum('losses') + $lost, 'counts' => $sum('counts'), 'transit' => $transit, 'review' => $review];
    $totals['accounted'] = $totals['on_hand'] + $totals['dispensed'] + $totals['losses'] - $totals['counts'] + $transit + $review;
    $timeline = all("SELECT s.*, l.name AS location, u.full_name FROM stock_movements s JOIN locations l ON l.id = s.location_id
                     JOIN users u ON u.id = s.user_id WHERE s.batch_id = ? AND s.kind <> 'DISPENSE' ORDER BY s.occurred_at, s.id", [$batchId]);
    $given = dispensing_register('2000-01-01', '2100-01-01', null, $batchId);
    $people = count(array_unique(array_column(array_filter($given, fn($g) => !$g['reversed']), 'patient_id')));
    return ['places' => $places, 'totals' => $totals, 'timeline' => $timeline, 'given' => $given, 'people' => $people];
}

/** Counts of open work for the dashboard. */
function open_work(array $user): array
{
    $everywhere = sees_everything($user);
    $place = (int) $user['location_id'];
    $v = $everywhere ? '1 = 1' : "(source_id = $place OR destination_id = $place)";
    $l = $everywhere ? '1 = 1' : "location_id = $place";
    $late = date('Y-m-d H:i:s', time() - OVERDUE_DAYS * 86400);
    $row = one("SELECT COALESCE(SUM(status = 'REQUESTED'), 0) AS requested, COALESCE(SUM(status = 'APPROVED'), 0) AS approved,
        COALESCE(SUM(status = 'TRANSIT'), 0) AS transit, COALESCE(SUM(status = 'TRANSIT' AND issued_at < ?), 0) AS overdue,
        COALESCE(SUM(status = 'DISCREPANCY'), 0) AS differences FROM vouchers WHERE $v", [$late]);
    $row['adjustments'] = val("SELECT COUNT(*) FROM adjustments WHERE status = 'PENDING' AND $l");
    $row['reviews'] = val("SELECT COUNT(*) FROM review_items WHERE resolved_at IS NULL AND $l");
    return array_map('intval', $row);
}

function sees_everything(array $user): bool
{
    return in_array($user['role'], ['PHARMACIST', 'STORES', 'MANAGER'], true);
}
