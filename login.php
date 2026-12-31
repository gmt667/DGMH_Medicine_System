<?php
require __DIR__ . '/includes/web.php';
start_session();
security_headers();
if (val('SELECT COUNT(*) FROM users') == 0) {
    redirect('install.php');
}
if (current_user()) {
    redirect('index.php');
}
handle_post(['login' => function () {
    $user = check_login(post('username'), post('password'));
    if (!$user) {
        throw new RuleError('The username or password is wrong.');
    }
    $waiting = post('next') === 'offline.php' ? 'offline.php' : 'index.php';
    sign_in($user);
    return ['Welcome, ' . $user['full_name'] . '.', $waiting];
}]);
page_start('Sign in', 'DGMH Medicine Stock and Dispensing Management System');
?>
<div id="waiting" class="message warn" hidden></div>
<form method="post" class="box">
    <?= form_token('login') ?>
    <?= field('Username', 'username', 'text', '', 'required autocomplete="username" autofocus autocapitalize="none"') ?>
    <br><?= field('Password', 'password', 'password', '', 'required autocomplete="current-password"') ?>
    <input type="hidden" name="next" id="next" value="">
    <div class="actions"><button>Sign in</button></div>
</form>
<p class="note">Forgotten password? Ask the system administrator to set a new one.</p>
<script src="assets/store.js" defer></script><script src="assets/login.js" defer></script>
<?php page_end();
