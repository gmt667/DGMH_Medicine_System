<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST']);
handle_post(['resolve' => function () use ($user) {
    resolve_review($user, (int) post('id'), post('note'));
    return ['The problem was marked as resolved.', 'reviews.php'];
}]);
$names = ['NEGATIVE' => 'Stock below zero', 'OVER_SUPPLY' => 'More given than owed', 'UNUSABLE' => 'Expired or blocked batch given'];
$sql = 'SELECT r.*, l.name AS location, u.full_name FROM review_items r JOIN locations l ON l.id = r.location_id LEFT JOIN users u ON u.id = r.resolved_by';
page_start('Problems to review', 'These were found when offline entries reached the server. The medicine had already been given, so the records were kept.');
table(['Found' => '', 'Location' => '', 'Problem' => '', 'Details' => '', 'Action' => ''], array_map(fn($r) => [dt($r['created_at']), $r['location'], $names[$r['kind']], $r['detail'],
    html('<form method="post" class="inline">' . form_token('resolve') . '<input type="hidden" name="id" value="' . $r['id'] . '"><input name="note" aria-label="What was done" placeholder="What was done" required maxlength="250"><button>Resolve</button></form>')],
    all("$sql WHERE r.resolved_at IS NULL ORDER BY r.id")), 'There are no open problems.');
echo '<h2>Resolved</h2>';
table(['Found' => '', 'Location' => '', 'Problem' => '', 'Details' => '', 'What was done' => '', 'By' => ''], array_map(fn($r) => [dt($r['created_at']), $r['location'], $names[$r['kind']], $r['detail'], $r['note'], $r['full_name']],
    all("$sql WHERE r.resolved_at IS NOT NULL ORDER BY r.resolved_at DESC LIMIT 50")));
page_end();
