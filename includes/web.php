<?php
// Sign-in session, form protection and page layout. Every screen starts here.

require_once __DIR__ . '/reports.php';

const ROLE_NAMES = [
    'PHARMACIST' => 'Pharmacist', 'STORES' => 'Stores officer', 'DISPENSER' => 'Dispenser', 'NURSE' => 'Ward nurse',
    'RECEIVER' => 'Facility receiving officer', 'MANAGER' => 'Hospital manager', 'ADMIN' => 'System administrator',
];
const PLACE_NAMES = ['STORE' => 'Main store', 'DISPENSARY' => 'Outpatient dispensary', 'WARD' => 'Ward or department', 'FACILITY' => 'Linked facility'];
const STATUS_NAMES = [
    'REQUESTED' => ['Waiting for approval', 'wait'], 'APPROVED' => ['Ready to issue', 'wait'], 'REJECTED' => ['Rejected', 'bad'],
    'TRANSIT' => ['In transit', 'wait'], 'RECEIVED' => ['Received', 'good'], 'DISCREPANCY' => ['Difference found', 'bad'],
    'CLOSED' => ['Closed', 'good'], 'OPEN' => ['Medicine still owed', 'wait'], 'COMPLETE' => ['Complete', 'good'],
    'PENDING' => ['Waiting for approval', 'wait'], 'MATCHED' => ['Matches', 'good'], 'USABLE' => ['Usable', 'good'], 'BLOCKED' => ['Blocked', 'bad'],
];

set_exception_handler(function (Throwable $error) {
    error_log((string) $error);
    if (!headers_sent()) {
        http_response_code(500);
    }
    $setup = $error instanceof PDOException && in_array($error->errorInfo[1] ?? 0, [1049, 1146], true);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Problem</title><link rel="stylesheet" href="assets/style.css"><main class="narrow"><h1>'
        . ($setup ? 'The system is not installed yet' : 'Something went wrong') . '</h1><p>'
        . ($setup ? 'Open <a href="install.php">install.php</a> to create the database.'
            : 'Nothing was saved. Check that MySQL is running, then try again. The details are in the PHP error log.') . '</p></main></html>';
});

/** Hosting companies often handle HTTPS in front of PHP and report it in a header. */
function is_https(): bool
{
    return ($_SERVER['HTTPS'] ?? 'off') !== 'off' || (ONLINE && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function start_session(): void
{
    if (ONLINE && !is_https()) {
        header('Location: https://' . preg_replace('/[^A-Za-z0-9.:-]/', '', $_SERVER['HTTP_HOST'] ?? '') . strtok($_SERVER['REQUEST_URI'] ?? '/', "\r\n"), true, 308);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('dgmh_session');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string) (SESSION_MINUTES * 60));
    session_start();
    if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > SESSION_MINUTES * 60) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['flash'][] = ['info', 'You were signed out because the system was not used for a while.'];
    }
    $_SESSION['seen'] = time();
}

function security_headers(): void
{
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'; base-uri 'self'");
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    if (ONLINE) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');
}

/** The signed-in user, read again from the database on every page. */
function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = isset($_SESSION['user_id']) ? load_user((int) $_SESSION['user_id']) : null;
        if ($user && (!$user['is_active'] || ($_SESSION['stamp'] ?? '') !== substr($user['password_hash'], -12))) {
            $_SESSION = [];
            $user = null;
        }
    }
    return $user;
}

function sign_in(array $user): void
{
    session_regenerate_id(true);
    $_SESSION = ['user_id' => $user['id'], 'stamp' => substr($user['password_hash'], -12), 'csrf' => bin2hex(random_bytes(24)), 'seen' => time()];
}

/** Put this at the top of a page. An empty list means every signed-in user. */
function page_user(array $roles = []): array
{
    start_session();
    security_headers();
    $user = current_user();
    if (!$user) {
        redirect('login.php');
    }
    if ($user['must_change_password'] && basename($_SERVER['SCRIPT_NAME']) !== 'password.php') {
        redirect('password.php');
    }
    if ($roles && !in_array($user['role'], $roles, true)) {
        stop(403, 'You cannot open this page', 'Your role does not include it. Ask the system administrator if this is wrong.');
    }
    return $user;
}

function redirect(string $url): void
{
    header("Location: $url", true, 303);
    exit;
}

function stop(int $code, string $title, string $message): void
{
    http_response_code($code);
    page_start($title);
    echo '<p>' . e($message) . '</p><p><a href="index.php">Go to the dashboard</a></p>';
    page_end();
    exit;
}

function not_found(string $what): void
{
    stop(404, 'Not found', "This $what does not exist, or you cannot open it.");
}

// -------------------------------------------------------------------- forms

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
}

/** Hidden fields for every form: proof of origin, and a number used once. */
function form_token(string $action): string
{
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '"><input type="hidden" name="once" value="' . bin2hex(random_bytes(8))
        . '"><input type="hidden" name="action" value="' . e($action) . '">';
}

$FORM_ERROR = null;

/**
 * Handle a submitted form. $actions maps an action name to a function that
 * returns [message, page to open]. A broken rule shows a message and keeps
 * what the user typed.
 */
function handle_post(array $actions): void
{
    global $FORM_ERROR;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    if (!hash_equals(csrf_token(), (string) ($_POST['csrf'] ?? ''))) {
        $FORM_ERROR = 'This form is out of date. Nothing was saved. Please send it again.';
        return;
    }
    $action = $actions[$_POST['action'] ?? ''] ?? null;
    if (!$action) {
        $FORM_ERROR = 'This action is not available.';
        return;
    }
    $once = (string) ($_POST['once'] ?? '');
    if (isset($_SESSION['done'][$once])) {
        flash('info', 'This was already saved. It was not saved twice.');
        redirect($_SESSION['done'][$once]);
    }
    try {
        [$message, $url] = $action();
    } catch (RuleError $error) {
        $FORM_ERROR = $error->getMessage();
        return;
    }
    $_SESSION['done'] = array_slice(($_SESSION['done'] ?? []) + [$once => $url], -30, null, true);
    flash('good', $message);
    redirect($url);
}

function flash(string $kind, string $message): void
{
    $_SESSION['flash'][] = [$kind, $message];
}

/** What the user typed before an error, or the default. */
function old(string $name, $default = '')
{
    global $FORM_ERROR;
    return $FORM_ERROR !== null && isset($_POST[$name]) && is_string($_POST[$name]) ? $_POST[$name] : $default;
}

function post(string $name): string
{
    return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
}

function post_list(string $name): array
{
    return is_array($_POST[$name] ?? null) ? array_filter($_POST[$name], 'is_string') : [];
}

function get_int(string $name): ?int
{
    return isset($_GET[$name]) && is_string($_GET[$name]) && ctype_digit($_GET[$name]) ? (int) $_GET[$name] : null;
}

function get_text(string $name): string
{
    return is_string($_GET[$name] ?? null) ? trim($_GET[$name]) : '';
}

function get_date(string $name, string $default): string
{
    try {
        return isset($_GET[$name]) ? valid_date(get_text($name), 'Date') : $default;
    } catch (RuleError $error) {
        return $default;
    }
}

/** A labelled input. $more holds extra HTML attributes written by the program. */
function field(string $label, string $name, string $type = 'text', $value = '', string $more = 'required', string $hint = ''): string
{
    $id = 'f_' . $name;
    $help = $hint ? '<small id="' . $id . '_hint">' . e($hint) . '</small>' : '';
    return '<div class="field"><label for="' . $id . '">' . e($label) . '</label><input id="' . $id . '" name="' . $name . '" type="' . $type . '" value="'
        . e($type === 'password' ? '' : old($name, $value)) . '" ' . $more . ($hint ? ' aria-describedby="' . $id . '_hint"' : '') . '>' . $help . '</div>';
}

function choice(string $label, string $name, array $options, $value = '', string $more = 'required', string $empty = 'Choose'): string
{
    return '<div class="field"><label for="f_' . $name . '">' . e($label) . '</label><select id="f_' . $name . '" name="' . $name . '" ' . $more . '>'
        . options($options, old($name, $value), $empty) . '</select></div>';
}

function options(array $options, $selected = '', ?string $empty = 'Choose'): string
{
    $html = $empty === null ? '' : '<option value="">' . e($empty) . '</option>';
    foreach ($options as $value => $text) {
        $html .= '<option value="' . e($value) . '"' . ((string) $value === (string) $selected ? ' selected' : '') . '>' . e($text) . '</option>';
    }
    return $html;
}

function medicine_options(): array
{
    return array_column(array_map(fn($m) => ['id' => $m['id'], 'label' => medicine_label($m) . " ({$m['unit']})"],
        all('SELECT * FROM medicines WHERE is_active = 1 ORDER BY name, strength')), 'label', 'id');
}

function location_options(bool $withStore = true): array
{
    return array_column(all('SELECT id, name FROM locations WHERE is_active = 1' . ($withStore ? '' : " AND kind <> 'STORE'") . ' ORDER BY kind, name'), 'name', 'id');
}

function batch_options(int $locationId, bool $allHere = false): array
{
    $result = [];
    $rows = $allHere ? with_labels(all('SELECT b.id, b.number, b.expiry_date, m.name, m.strength, m.form, SUM(s.quantity) AS balance FROM stock_movements s
        JOIN batches b ON b.id = s.batch_id JOIN medicines m ON m.id = b.medicine_id WHERE s.location_id = ? GROUP BY b.id ORDER BY m.name, m.strength, b.expiry_date', [$locationId]))
        : batches_in_stock($locationId);
    foreach ($rows as $b) {
        $result[$b['id']] = "{$b['label']}, batch {$b['number']}, expires " . d($b['expiry_date']);
    }
    asort($result);
    return $result;
}

/** Repeating rows of medicine and quantity, used on RIVs and prescriptions. */
function medicine_rows(string $quantityLabel, bool $instructions = false): string
{
    $options = medicine_options();
    $chosen = post_list('medicine') ?: [''];
    $quantities = post_list('quantity');
    $notes = post_list('instructions');
    $html = '<fieldset class="rows" data-rows><legend>Medicines</legend>';
    foreach (array_values($chosen) as $i => $id) {
        $html .= '<div class="row"><label>Medicine<select name="medicine[]" required>' . options($options, $id) . '</select></label>'
            . '<label class="small">' . e($quantityLabel) . '<input name="quantity[]" type="number" min="1" max="10000000" inputmode="numeric" required value="' . e($quantities[$i] ?? '') . '"></label>'
            . ($instructions ? '<label>Instructions on the prescription<input name="instructions[]" maxlength="200" value="' . e($notes[$i] ?? '') . '"></label>' : '')
            . '<button type="button" class="link" data-remove>Remove</button></div>';
    }
    return $html . '<button type="button" class="second" data-add>Add another medicine</button></fieldset>';
}

function posted_rows(): array
{
    $rows = [];
    $quantities = post_list('quantity');
    $notes = post_list('instructions');
    foreach (post_list('medicine') as $i => $id) {
        if ($id !== '') {
            $rows[] = ['medicine' => $id, 'quantity' => $quantities[$i] ?? '', 'instructions' => $notes[$i] ?? ''];
        }
    }
    return $rows;
}

// ------------------------------------------------------------------- output

function n($number): string
{
    return $number === null ? '' : str_replace('-', '−', number_format((float) $number, floor((float) $number) == $number ? 0 : 1));
}

function d(?string $date): string
{
    return $date ? date('d/m/Y', strtotime($date)) : '';
}

function dt(?string $date): string
{
    return $date ? date('d/m/Y H:i', strtotime($date)) : '';
}

function badge(string $status): string
{
    [$text, $kind] = STATUS_NAMES[$status] ?? [$status, 'wait'];
    return '<span class="badge ' . $kind . '">' . e($text) . '</span>';
}

/**
 * Draw a table. $columns: heading => 'n' for numbers or ''.
 * Cells that are ['html' => ...] were built by the program; others are escaped.
 */
function table(array $columns, array $rows, string $empty = 'Nothing to show.', string $caption = ''): void
{
    if (!$rows) {
        echo '<p class="empty">' . e($empty) . '</p>';
        return;
    }
    echo '<div class="scroll" tabindex="0" role="region" aria-label="' . e($caption ?: 'Table') . '"><table>' . ($caption ? '<caption>' . e($caption) . '</caption>' : '') . '<thead><tr>';
    foreach ($columns as $name => $kind) {
        echo '<th scope="col"' . ($kind === 'n' ? ' class="n"' : '') . '>' . e($name) . '</th>';
    }
    echo '</tr></thead><tbody>';
    $kinds = array_values($columns);
    foreach ($rows as $row) {
        echo '<tr>';
        foreach (array_values($row) as $i => $cell) {
            echo '<td' . (($kinds[$i] ?? '') === 'n' ? ' class="n"' : '') . '>' . (is_array($cell) ? $cell['html'] : e(($kinds[$i] ?? '') === 'n' && is_numeric($cell) ? n($cell) : $cell)) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

function collector(array $row): string
{
    return match ($row['collected_by']) {
        'GUARDIAN' => "Guardian: {$row['guardian_name']}",
        'WARD' => 'Given on the ward',
        default => 'Patient',
    };
}

function link_to(string $url, string $text): array
{
    return ['html' => '<a href="' . e($url) . '">' . e($text) . '</a>'];
}

function html(string $html): array
{
    return ['html' => $html];
}

function send_csv(string $name, array $columns, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_keys($columns), ',', '"', '');
    foreach ($rows as $row) {
        // A leading = + - or @ could run as a formula in a spreadsheet.
        fputcsv($out, array_map(function ($cell) {
            $cell = is_array($cell) ? html_entity_decode(strip_tags($cell['html']), ENT_QUOTES) : (string) $cell;
            return !is_numeric($cell) && preg_match('/^[=+\-@\t\r]/', $cell) ? "'" . $cell : $cell;
        }, array_values($row)), ',', '"', '');
    }
    exit;
}

function menu(array $user): array
{
    $role = $user['role'];
    $items = ['index.php' => 'Dashboard'];
    if (can_dispense($user)) {
        $items += ['patients.php' => 'Patients', 'prescriptions.php' => 'Medicine owed', 'offline.php' => 'Offline dispensing'];
    }
    if ($role !== 'ADMIN') {
        $items += ['stock.php' => 'Stock', 'stock_card.php' => 'Stock card', 'vouchers.php' => 'Vouchers (RIV)'];
    }
    if ($role === 'STORES') {
        $items += ['receive.php' => 'Receive from supplier'];
    }
    if (!in_array($role, ['ADMIN', 'MANAGER'], true)) {
        $items += ['counts.php' => 'Counts and losses'];
    }
    if (in_array($role, ['PHARMACIST', 'STORES', 'MANAGER'], true)) {
        $items += ['batches.php' => 'Batches and trace'];
    }
    if ($role === 'PHARMACIST') {
        $items += ['reviews.php' => 'Problems to review', 'medicines.php' => 'Medicines'];
    }
    if ($role !== 'ADMIN') {
        $items += ['reports.php' => 'Reports'];
    }
    if ($role === 'ADMIN') {
        $items += ['users.php' => 'Users', 'locations.php' => 'Locations', 'backup.php' => 'Backup'];
    }
    if (in_array($role, ['ADMIN', 'PHARMACIST', 'MANAGER'], true)) {
        $items += ['audit.php' => 'Activity log'];
    }
    return $items;
}

function page_start(string $title, string $note = ''): void
{
    global $FORM_ERROR;
    $user = current_user();
    $here = basename($_SERVER['SCRIPT_NAME']);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
        . e($title) . ' | ' . APP_NAME . '</title><link rel="stylesheet" href="assets/style.css"><script src="assets/app.js" defer></script></head><body'
        . ($user && can_dispense($user) ? ' data-offline="' . e($user['username']) . '"' : '') .  ($here === 'label.php' ? ' class="no-heading"' : '') . '><a class="skip" href="#main">Skip to content</a>';
    if ($user) {
        echo '<header><button type="button" class="menu" aria-expanded="false" aria-controls="nav">Menu</button><strong>' . APP_NAME . '</strong><span class="who">'
            . e($user['full_name']) . '<small>' . e(ROLE_NAMES[$user['role']] . ($user['location_name'] ? ', ' . $user['location_name'] : ''))
            . '</small></span><a href="password.php">Password</a><form method="post" action="logout.php" data-logout><input type="hidden" name="csrf" value="' . csrf_token() . '"><button class="link">Sign out</button></form></header><nav id="nav" aria-label="Main">';
        if (!$user['must_change_password']) {
            foreach (menu($user) as $url => $text) {
                echo '<a href="' . $url . '"' . ($url === $here ? ' aria-current="page"' : '') . '>' . e($text) . '</a>';
            }
        }
        echo '</nav>';
    }
    if (DEMO_SITE) {
        $notice = '<div class="message warn"><strong>Demonstration only.</strong> Every patient here is invented. Do not enter real patients.</div>';
    }
    $printed = $user ? '<div class="print-only print-head"><strong>David Gordon Memorial Hospital</strong><br>' . APP_NAME . '<br>Printed ' . dt(now()) . ' by ' . e($user['full_name']) . '</div>' : '';
    echo '<main id="main"' . ($user ? '' : ' class="narrow"') . '>' . $printed . ($notice ?? '') . '<h1>' . e($title) . '</h1>' . ($note ? '<p class="note">' . e($note) . '</p>' : '');
    foreach ($_SESSION['flash'] ?? [] as [$kind, $message]) {
        echo '<div class="message ' . $kind . '" role="status">' . e($message) . '</div>';
    }
    unset($_SESSION['flash']);
    if ($FORM_ERROR !== null) {
        echo '<div class="message bad" role="alert"><strong>Not saved.</strong> ' . e($FORM_ERROR) . '</div>';
    }
}

function page_end(): void
{
    echo '</main></body></html>';
}

// ------------------------------------------------------------ patient privacy

/**
 * Staff can open patients known at their own location. Another patient can be
 * opened only after typing the exact patient number. Pharmacists can open all.
 */
function may_open_patient(array $user, int $patientId): bool
{
    if (!can_dispense($user)) {
        return false;
    }
    return $user['role'] === 'PHARMACIST' || isset($_SESSION['found'][$patientId])
        || (bool) val('SELECT 1 FROM patients p WHERE p.id = ? AND (p.location_id = ? OR EXISTS
            (SELECT 1 FROM prescriptions x WHERE x.patient_id = p.id AND x.location_id = ?))', [$patientId, $user['location_id'], $user['location_id']]);
}
