<?php
require __DIR__ . '/includes/web.php';
$user = page_user();
handle_post(['change' => function () use ($user) {
    change_password($user, post('current'), post('new'), post('repeat'));
    sign_in(load_user((int) $user['id']));
    return ['Your password was changed.', 'index.php'];
}]);
page_start('Change password', $user['must_change_password'] ? 'Choose your own password before you continue.' : 'Use at least ' . MIN_PASSWORD . ' characters. Do not share it.');
?>
<form method="post" class="box">
    <?= form_token('change') ?>
    <div class="grid">
    <?= field('Current password', 'current', 'password', '', 'required autocomplete="current-password"') ?>
    <?= field('New password', 'new', 'password', '', 'required autocomplete="new-password" minlength="' . MIN_PASSWORD . '"') ?>
    <?= field('New password again', 'repeat', 'password', '', 'required autocomplete="new-password"') ?>
    </div>
    <div class="actions"><button>Change password</button></div>
</form>
<?php page_end();
