<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['ADMIN']);
$id = get_int('id');
$row = $id ? load_user($id) : null;
if ($id && !$row) {
    not_found('user');
}
handle_post(['save' => function () use ($user, $id) {
    save_user($user, $id, $_POST);
    return ['The user was saved.', 'users.php'];
}]);
$row ??= ['username' => '', 'full_name' => '', 'role' => '', 'location_id' => '', 'is_active' => 1];
page_start($id ? 'Change user' : 'Users', 'Give each person their own account. Do not delete people who leave; clear “Active” so their old entries keep a name.');
?>
<form method="post" class="box">
    <?= form_token('save') ?>
    <div class="grid">
    <?= field('Username', 'username', 'text', $row['username'], 'required maxlength="40" autocapitalize="none" autocomplete="off"') . field('Full name', 'full_name', 'text', $row['full_name'], 'required maxlength="100"')
        . choice('Role', 'role', ROLE_NAMES, $row['role']) . choice('Location', 'location_id', location_options(), $row['location_id'], '', 'None')
        . field($id ? 'New temporary password' : 'Temporary password', 'password', 'password', '', ($id ? '' : 'required ') . 'autocomplete="new-password" minlength="' . MIN_PASSWORD . '"', $id ? 'Leave empty to keep the present password' : 'The user must change it at the first sign-in') ?>
    </div>
    <label class="check"><input type="checkbox" name="is_active" value="1"<?= $row['is_active'] ? ' checked' : '' ?>>Active</label>
    <div class="actions"><button><?= $id ? 'Save changes' : 'Add user' ?></button></div>
</form>
<?php
table(['Username' => '', 'Name' => '', 'Role' => '', 'Location' => '', 'State' => ''], array_map(fn($u) => [link_to("users.php?id={$u['id']}", $u['username']), $u['full_name'], ROLE_NAMES[$u['role']], $u['location'] ?? '',
    !$u['is_active'] ? 'Not active' : ($u['locked_until'] > now() ? 'Locked for a short time' : 'Active')], all('SELECT u.*, l.name AS location FROM users u LEFT JOIN locations l ON l.id = u.location_id ORDER BY u.username')));
page_end();
