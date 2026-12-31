<?php
// First set-up. It works only once. On your own computer it opens through
// localhost. On a public server it asks for the SETUP_KEY in config.local.php.
require __DIR__ . '/includes/web.php';
require __DIR__ . '/includes/demo.php';
start_session();
security_headers();
// A public server can pass requests on from a local address, so ONLINE and the
// forwarding header are checked as well.
$local = !ONLINE && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) && !isset($_SERVER['HTTP_X_FORWARDED_FOR']);
if (!$local && (strlen(SETUP_KEY) < 20 || str_starts_with(SETUP_KEY, 'change-this'))) {
    stop_install('On your own computer, open http://localhost/dgmh/install.php. On a public server, first put a SETUP_KEY of 20 or more characters in config.local.php.');
}
function stop_install(string $message): void
{
    http_response_code(403);
    page_start('Set up the system');
    echo '<p>' . e($message) . '</p><p><a href="login.php">Go to sign in</a></p>';
    page_end();
    exit;
}
try {
    if ($local) {
        connect(false)->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', DB_NAME) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }
    if (!db()->query("SHOW TABLES LIKE 'audit_log'")->fetch()) {
        run_sql_file(db(), __DIR__ . '/sql/schema.sql');
    }
} catch (PDOException $error) {
    stop_install('Could not prepare the database. ' . ($local ? 'Start MySQL in the XAMPP Control Panel and check config.php. Details: ' . $error->getMessage() : 'Check the database settings in config.local.php.'));
}
if (val('SELECT COUNT(*) FROM users') > 0) {
    stop_install('The system is already set up.');
}
handle_post(['install' => function () use ($local) {
    if (!$local && !hash_equals(SETUP_KEY, post('setup_key'))) {
        sleep(2);
        throw new RuleError('The setup key is wrong.');
    }
    $username = mb_strtolower(trim(post('username')));
    if (post('password') !== post('repeat')) {
        throw new RuleError('The two passwords do not match.');
    }
    if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) {
        throw new RuleError('Use 3 or more letters, numbers, dots or dashes for the username.');
    }
    check_password_rules(post('password'), $username);
    $name = text(post('full_name'), 'Full name', 100);
    $demo = post('demo') === '1';
    $demoPassword = DEMO_PASSWORD;
    if ($demo && !$local) {
        // The usual demonstration password is printed in the README.
        $demoPassword = post('demo_password');
        check_password_rules($demoPassword, $username);
        if ($demoPassword === DEMO_PASSWORD || $demoPassword === post('password')) {
            throw new RuleError('Choose a demonstration password that is not in the README and is not your own.');
        }
    }
    $id = transaction(function () use ($username, $name, $demo, $demoPassword) {
        if ($demo) {
            load_demo($demoPassword);
        }
        return save_record(['id' => null], 'users', null, ['username' => $username, 'full_name' => $name, 'role' => 'ADMIN', 'password_hash' => password_hash(post('password'), PASSWORD_DEFAULT), 'must_change_password' => 0], 'user', $username);
    });
    sign_in(load_user($id));
    return [$demo ? 'The demonstration is ready.' : 'The system is ready. Add your locations, then your users.', $demo ? 'users.php' : 'locations.php'];
}]);
page_start('Set up the system', 'Create the first administrator. This page closes afterwards.');
?>
<form method="post" class="box">
    <?= form_token('install') ?>
    <?= $local ? '' : field('Setup key from config.local.php', 'setup_key', 'password', '', 'required autocomplete="off"') . '<br>' ?>
    <?= field('Your full name', 'full_name', 'text', '', 'required maxlength="100"') ?><br>
    <?= field('Administrator username', 'username', 'text', 'admin', 'required autocapitalize="none"') ?><br>
    <?= field('Password', 'password', 'password', '', 'required minlength="' . MIN_PASSWORD . '" autocomplete="new-password"', 'At least ' . MIN_PASSWORD . ' characters') ?><br>
    <?= field('Password again', 'repeat', 'password', '', 'required autocomplete="new-password"') ?>
    <label class="check"><input type="checkbox" name="demo" value="1">Add demonstration data (invented patients and stock). Do not use this for real work.</label>
    <?= $local ? '' : field('Password for the demonstration accounts', 'demo_password', 'password', '', 'autocomplete="new-password"', 'Needed only with demonstration data. The usual one is public on GitHub.') ?>
    <div class="actions"><button>Set up</button></div>
</form>
<?php page_end();
