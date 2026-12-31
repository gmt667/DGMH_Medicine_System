<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'DISPENSER', 'NURSE']);
if (!can_dispense($user)) {
    stop(403, 'You cannot open this page', 'Your account has no dispensing location.');
}
$text = '';
$rows = [];
// Searching is sent as a form, so names do not appear in the web address.
if (post('action') === 'search' && hash_equals(csrf_token(), post('csrf'))) {
    $text = trim(post('text'));
    $exact = one('SELECT * FROM patients WHERE number = ?', [mb_strtoupper($text)]);
    if ($exact) {
        $_SESSION['found'][$exact['id']] = true;
        audit($user, 'Find patient by number', $exact['number']);
        $rows = [$exact];
    } elseif (mb_strlen($text) >= 2) {
        $like = '%' . addcslashes($text, '%_\\') . '%';
        $params = [$like, $like];
        $scope = '';
        if ($user['role'] !== 'PHARMACIST') {
            $scope = ' AND (p.location_id = ? OR EXISTS (SELECT 1 FROM prescriptions x WHERE x.patient_id = p.id AND x.location_id = ?))';
            array_push($params, $user['location_id'], $user['location_id']);
        }
        $rows = all("SELECT p.* FROM patients p WHERE (p.name LIKE ? OR p.number LIKE ?) $scope ORDER BY p.name LIMIT 50", $params);
    }
} else {
    handle_post(['register' => function () use ($user) {
        $id = register_patient($user, post('name'), post('sex'), post('birth_year'), post('number'));
        return ['The patient was registered.', "patient.php?id=$id"];
    }]);
}
page_start('Patients', 'Search before you register someone. For a patient from another location, type the full patient number.');
?>
<form method="post" class="inline">
    <?= form_token('search') ?>
    <label>Patient number or name <input name="text" value="<?= e($text) ?>" required minlength="2" autocomplete="off" autofocus></label><button>Search</button>
</form>
<?php
if ($text !== '') {
    table(['Number' => '', 'Name' => '', 'Sex' => '', 'Born' => ''], array_map(fn($p) => [link_to("patient.php?id={$p['id']}", $p['number']), $p['name'], $p['sex'] === 'F' ? 'Female' : 'Male', $p['birth_year']], $rows),
        'No patient found. Check the spelling, or register the patient below.');
}
?>
<h2>Register a new patient</h2>
<form method="post" class="box">
    <?= form_token('register') ?>
    <div class="grid">
    <?= field('Name', 'name', 'text', '', 'required maxlength="120" autocomplete="off"') ?>
    <?= choice('Sex', 'sex', ['F' => 'Female', 'M' => 'Male']) ?>
    <?= field('Year of birth', 'birth_year', 'number', '', 'required min="1900" max="' . date('Y') . '"') ?>
    <?= field('Hospital or health passport number', 'number', 'text', '', 'maxlength="30" autocomplete="off"', 'Leave empty to let the system give a number') ?>
    </div>
    <div class="actions"><button>Register</button></div>
</form>
<?php page_end();
