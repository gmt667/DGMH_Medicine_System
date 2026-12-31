<?php
require __DIR__ . '/includes/web.php';
start_session();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals(csrf_token(), post('csrf'))) {
    if ($user = current_user()) {
        audit($user, 'Sign out', $user['username']);
    }
    $_SESSION = [];
    session_regenerate_id(true);
}
redirect('login.php');
