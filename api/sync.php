<?php
// Receives entries made offline. GET returns the form key; POST saves one entry.
require __DIR__ . '/../includes/web.php';
start_session();
security_headers();
header('Content-Type: application/json');
$user = current_user();
if (!$user || $user['must_change_password']) {
    http_response_code(401);
    exit('{}');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    exit(json_encode(['csrf' => csrf_token(), 'user' => $user['username']]));
}
if (!hash_equals(csrf_token(), (string) ($_SERVER['HTTP_X_CSRF'] ?? ''))) {
    http_response_code(401);
    exit('{}');
}
try {
    $body = file_get_contents('php://input', false, null, 0, 100000);
    $result = post_offline_entry($user, json_decode($body, true));
    echo json_encode(['saved' => true, 'created' => $result['created']]);
} catch (RuleError $error) {
    audit($user, 'Offline entry refused', '', $error->getMessage());
    echo json_encode(['saved' => false, 'message' => $error->getMessage()]);
}
