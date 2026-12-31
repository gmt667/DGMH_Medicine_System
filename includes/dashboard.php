<?php
// Figures and drawings for the dashboards. index.php chooses what each role sees.

require_once __DIR__ . '/web.php';

// A handover counts when at least one of its entries has not been reversed.
const SERVED_FROM = 'FROM handovers h JOIN dispensings d ON d.handover_id = h.id JOIN prescriptions p ON p.id = h.prescription_id
    WHERE NOT EXISTS (SELECT 1 FROM stock_movements r WHERE r.dispensing_id = d.id AND r.reverses_id IS NOT NULL)
    AND h.occurred_at >= ? AND h.occurred_at < ?';

// ------------------------------------------------------------------ figures

/** Different patients who received medicine between two dates. */
function patients_served(string $start, string $end, ?int $place = null): int
{
    $params = period($start, $end);
    return (int) val('SELECT COUNT(DISTINCT p.patient_id) ' . SERVED_FROM . filter('h.location_id', $place, $params), $params);
}

/** date => patients, with a zero for each day on which nobody was served. */
function patients_by_day(string $start, string $end, ?int $place = null): array
{
    $params = period($start, $end);
    $found = array_column(all('SELECT DATE(h.occurred_at) AS day, COUNT(DISTINCT p.patient_id) AS n ' . SERVED_FROM
        . filter('h.location_id', $place, $params) . ' GROUP BY day', $params), 'n', 'day');
    return fill_days($found, $start, $end);
}

function fill_days(array $found, string $start, string $end): array
{
    $days = [];
    for ($day = $start; $day <= $end; $day = date('Y-m-d', strtotime("$day +1 day"))) {
        $days[$day] = (int) ($found[$day] ?? 0);
    }
    return $days;
}

/** location name => patients, for every active place that dispenses. */
function patients_by_location(string $start, string $end): array
{
    $found = array_column(all('SELECT h.location_id, COUNT(DISTINCT p.patient_id) AS n ' . SERVED_FROM . ' GROUP BY h.location_id', period($start, $end)), 'n', 'location_id');
    $result = [];
    foreach (location_options(false) as $id => $name) {
        $result[$name] = (int) ($found[$id] ?? 0);
    }
    arsort($result);
    return $result;
}

/** Prescriptions written in the period, and how many were filled on the first visit. */
function first_visit_fill(string $start, string $end, ?int $place = null): array
{
    [$from, $to] = period($start, $end);
    $params = [$from, $to];
    $where = filter('p.location_id', $place, $params);
    $row = one("SELECT COUNT(*) AS total, COALESCE(SUM(complete), 0) AS filled FROM (
        SELECT p.id, NOT EXISTS (SELECT 1 FROM prescription_lines l WHERE l.prescription_id = p.id AND l.quantity >
            (SELECT COALESCE(SUM(d.quantity), 0) FROM dispensings d WHERE d.line_id = l.id AND d.handover_id =
                (SELECT MIN(h.id) FROM handovers h WHERE h.prescription_id = p.id))) AS complete
        FROM prescriptions p WHERE p.created_at >= ? AND p.created_at < ? $where
          AND EXISTS (SELECT 1 FROM handovers h WHERE h.prescription_id = p.id)) t", $params);
    return array_map('intval', $row);
}

/** One row of facts for each location, for the manager and the pharmacist. */
function location_overview(string $start, string $end, array $differences): array
{
    $patients = patients_by_location($start, $end);
    $shortages = [];
    foreach (stockouts($start, $end) as $s) {
        $shortages[$s['location']] = ($shortages[$s['location']] ?? 0) + $s['requests'];
    }
    $expiring = array_count_values(array_column(expiring(), 'location'));
    $problems = array_count_values(array_column($differences, 'location'));
    $counted = array_column(all("SELECT location_id, MAX(requested_at) AS t FROM adjustments WHERE kind = 'COUNT' AND status <> 'REJECTED' GROUP BY location_id"), 't', 'location_id');
    $rows = [];
    foreach (all('SELECT * FROM locations WHERE is_active = 1 ORDER BY kind, name') as $l) {
        $low = array_filter(consumption($l), fn($m) => $m['low']);
        $rows[] = ['id' => $l['id'], 'name' => $l['name'], 'patients' => $l['kind'] === 'STORE' ? null : $patients[$l['name']], 'low' => count($low),
            'shortages' => $shortages[$l['name']] ?? 0, 'expiring' => $expiring[$l['name']] ?? 0, 'differences' => $problems[$l['name']] ?? 0, 'counted' => $counted[$l['id']] ?? null];
    }
    return $rows;
}

/** Vouchers that wait at one stage, oldest first. */
function waiting_vouchers(string $where, array $params = []): array
{
    return all("SELECT v.*, s.name AS source, t.name AS destination, u.full_name, (SELECT COUNT(*) FROM voucher_lines l WHERE l.voucher_id = v.id) AS items
        FROM vouchers v JOIN locations s ON s.id = v.source_id JOIN locations t ON t.id = v.destination_id JOIN users u ON u.id = v.requested_by
        WHERE $where ORDER BY COALESCE(v.issued_at, v.approved_at, v.requested_at) LIMIT 8", $params);
}

function ago(?string $time): string
{
    if (!$time) {
        return 'Never';
    }
    $days = (int) round((strtotime(today()) - strtotime(substr($time, 0, 10))) / 86400);
    return $days <= 0 ? 'Today' : ($days === 1 ? 'Yesterday' : "$days days ago");
}

// ----------------------------------------------------------------- drawings

/** The heading of the page and the choice of period, which applies to the whole page. */
function dashboard_period(): array
{
    $days = in_array(get_int('days'), [7, 30, 90], true) ? get_int('days') : 30;
    return [$days, date('Y-m-d', strtotime('-' . ($days - 1) . ' days')), today()];
}

function period_choice(int $days): void
{
    echo '<form class="inline"><label>Period <select name="days" data-submit>' . options([7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'], $days, null) . '</select></label><noscript><button>Show</button></noscript></form>';
}

/** Work that this person can do now. Empty tasks are left out. */
function tasks(array $tasks): void
{
    $open = array_filter($tasks, fn($t) => $t[0] > 0);
    echo '<h2>To do now</h2>';
    if (!$open) {
        echo '<div class="message good">Nothing is waiting for you.</div>';
        return;
    }
    echo '<ul class="tasks">';
    foreach ($open as $t) {
        [$count, $text, $url] = $t;
        echo '<li' . (($t[3] ?? false) ? ' class="urgent"' : '') . '><a href="' . e($url) . '"><b>' . n($count) . '</b><span>' . e($text) . '</span>' . (($t[3] ?? false) ? '<span class="badge bad">Urgent</span>' : '') . '</a></li>';
    }
    echo '</ul>';
}

/** Key figures: [value, label, explanation, link or '', needs attention]. */
function figures(array $figures): void
{
    echo '<div class="cards">';
    foreach ($figures as [$value, $label, $note, $url, $alert]) {
        $tag = $url ? 'a href="' . e($url) . '"' : 'div';
        echo "<$tag class=\"card" . ($alert ? ' alert' : '') . '">' . e($label) . '<b>' . e(is_numeric($value) ? n($value) : $value) . '</b><small>' . e($note) . '</small></' . ($url ? 'a' : 'div') . '>';
    }
    echo '</div>';
}

/** Compare with the period of the same length before this one. */
function change_note(int $now, int $before, bool $hasHistory, int $days): string
{
    if (!$hasHistory) {
        return 'No earlier period to compare';
    }
    $difference = $now - $before;
    return $difference === 0 ? "Same as the $days days before" : n(abs($difference)) . ($difference > 0 ? ' more' : ' fewer') . " than the $days days before";
}

function panel(string $title, callable $content, string $note = '', bool $wide = false): void
{
    echo '<section class="panel' . ($wide ? ' whole' : '') . '"><h2>' . e($title) . '</h2>' . ($note ? '<p class="note">' . e($note) . '</p>' : '');
    $content();
    echo '</section>';
}

/** A round number at or above the largest value, for the top of the scale. */
function scale_top(int $largest): int
{
    if ($largest <= 4) {
        return 4;
    }
    $step = 10 ** floor(log10($largest));
    foreach ([1, 2, 4, 5, 6, 8, 10] as $m) {
        if ($m * $step >= $largest) {
            return (int) ($m * $step);
        }
    }
    return $largest;
}

/** Columns, one for each day. The same numbers are in a table under the chart. */
function day_chart(array $days, string $what): void
{
    if (!array_sum($days)) {
        echo '<p class="empty">No records in this period.</p>';
        return;
    }
    [$width, $height, $left, $bottom, $top] = [640, 210, 34, 26, 10];
    $max = scale_top(max($days));
    $plot = $height - $bottom - $top;
    $step = ($width - $left) / count($days);
    $bar = min(24, $step - 2);
    $total = count($days);
    $peak = array_search(max($days), $days);
    echo '<svg class="chart" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . e("$what each day. Highest: " . max($days) . ' on ' . d($peak)) . '">';
    foreach ([0, $max / 2, $max] as $line) {
        $y = $top + $plot - $line / $max * $plot;
        echo '<line class="grid-line" x1="' . $left . '" x2="' . $width . '" y1="' . $y . '" y2="' . $y . '"/><text x="' . ($left - 6) . '" y="' . ($y + 4) . '" text-anchor="end">' . n($line) . '</text>';
    }
    $i = 0;
    $every = (int) ceil($total / 7);
    foreach ($days as $day => $value) {
        $x = $left + $i * $step + ($step - $bar) / 2;
        $h = $value / $max * $plot;
        $y = $top + $plot - $h;
        $r = min(4, $bar / 2, $h);
        if ($value) {
            echo '<path class="mark" d="M' . round($x, 1) . ' ' . ($top + $plot) . 'V' . round($y + $r, 1) . 'q0 -' . $r . ' ' . $r . ' -' . $r . 'h' . round($bar - 2 * $r, 1) . 'q' . $r . ' 0 ' . $r . ' ' . $r . 'V' . ($top + $plot) . 'z"/>';
        }
        echo '<rect class="hit" x="' . round($left + $i * $step, 1) . '" y="' . $top . '" width="' . round($step, 1) . '" height="' . $plot . '" data-tip="' . e(d($day) . ': ' . n($value)) . '"/>';
        // Count labels back from today, so the last day always has one.
        if (($total - 1 - $i) % $every === 0) {
            $last = $i === $total - 1;
            echo '<text x="' . ($last ? $width : round($x + $bar / 2, 1)) . '" y="' . ($height - 8) . '" text-anchor="' . ($last ? 'end' : 'middle') . '">' . date('j M', strtotime($day)) . '</text>';
        }
        $i++;
    }
    echo '</svg><details><summary>Show the numbers</summary>';
    table(['Date' => '', $what => 'n'], array_map(fn($day, $value) => [d($day), $value], array_keys($days), $days));
    echo '</details>';
}

/** Horizontal bars. Each row is [label, value, text shown, needs attention, link]. */
function bars(array $rows, string $empty): void
{
    if (!$rows) {
        echo '<p class="empty">' . e($empty) . '</p>';
        return;
    }
    $max = max(1, ...array_map(fn($r) => abs($r[1]), $rows));
    echo '<ul class="bars">';
    foreach ($rows as $r) {
        [$label, $value, $text] = $r;
        $url = $r[4] ?? '';
        $name = $url ? '<a href="' . e($url) . '">' . e($label) . '</a>' : e($label);
        echo '<li data-tip="' . e("$label: $text") . '"><span class="name">' . $name . '</span><svg aria-hidden="true"><rect class="mark' . (($r[3] ?? false) ? ' low' : '') . '" width="' . round(abs($value) / $max * 100, 1) . '%" height="14" y="3" rx="3"/></svg><span class="value">'
            . e($text) . (($r[3] ?? false) ? ' <span class="badge bad">' . e($r[3]) . '</span>' : '') . '</span></li>';
    }
    echo '</ul>';
}

/** Months of stock left, shortest first. */
function stock_cover(array $medicines, int $limit = 8, bool $canOrder = false): void
{
    $known = array_filter($medicines, fn($m) => $m['months'] !== null || $m['stock'] <= 0);
    usort($known, fn($a, $b) => ($a['months'] ?? 0) <=> ($b['months'] ?? 0));
    bars(array_map(fn($m) => [$m['label'], min($m['months'] ?? 0, 12), $m['stock'] <= 0 ? 'None left' : ($m['months'] > 12 ? 'Over 12 months' : $m['months'] . ' months')
        . ($canOrder && $m['suggested'] ? ', order ' . n($m['suggested']) : ''), $m['low'] ? 'Low' : false], array_slice($known, 0, $limit)), 'There is not enough history yet. This needs a week of dispensing.');
    if (count($known) > $limit) {
        echo '<p><a href="reports.php?type=consumption">See all ' . count($known) . ' medicines</a></p>';
    }
}

function expiry_table(array $rows, bool $withPlace): void
{
    table(($withPlace ? ['Location' => ''] : []) + ['Medicine' => '', 'Batch' => '', 'Expires' => '', 'Quantity' => 'n'], array_map(fn($r) => [...($withPlace ? [$r['location']] : []), $r['label'], $r['number'],
        html(e(d($r['expiry_date'])) . ($r['days_left'] <= 0 ? ' <span class="badge bad">Expired</span>' : " ({$r['days_left']} days)")), $r['quantity']], array_slice($rows, 0, 8)), 'No batch expires in the next ' . EXPIRY_WARNING_DAYS . ' days.');
    if (count($rows) > 8) {
        echo '<p><a href="reports.php?type=expiry">See all ' . count($rows) . '</a></p>';
    }
}

function voucher_table(array $rows, string $timeColumn, string $timeTitle, string $empty): void
{
    table(['Voucher' => '', 'From' => '', 'To' => '', 'Items' => 'n', $timeTitle => ''], array_map(fn($v) => [link_to("voucher.php?id={$v['id']}", $v['number']), $v['source'], $v['destination'], $v['items'],
        html(e(ago($v[$timeColumn])) . ($v['status'] === 'TRANSIT' && strtotime($v['issued_at']) < time() - OVERDUE_DAYS * 86400 ? ' <span class="badge bad">Overdue</span>' : ''))], $rows), $empty);
}

function difference_bars(array $differences): void
{
    usort($differences, fn($a, $b) => abs($b['unexplained']) <=> abs($a['unexplained']));
    bars(array_map(fn($r) => ["{$r['label']}, {$r['location']}", $r['unexplained'], n(abs($r['unexplained'])) . ($r['unexplained'] > 0 ? ' missing' : ' extra')], array_slice($differences, 0, 10)),
        'No difference was found in the batches that were counted.');
}
