<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['ADMIN', 'PHARMACIST', 'MANAGER']);
$start = get_date('start', date('Y-m-d', strtotime('-7 days')));
$end = get_date('end', today());
$params = period($start, $end);
$action = get_text('action');
$who = get_int('user');
$where = filter('a.user_id', $who, $params);
if ($action !== '') {
    $where .= ' AND a.action = ?';
    $params[] = $action;
}
$page = max(get_int('page') ?? 1, 1);
$rows = all("SELECT a.*, u.full_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.created_at >= ? AND a.created_at < ? $where ORDER BY a.id DESC LIMIT 101 OFFSET " . ($page - 1) * 100, $params);
page_start('Activity log', 'Who did what, and when. Nobody can change or delete these records from the system.');
$actions = array_column(all('SELECT DISTINCT action FROM audit_log ORDER BY action'), 'action');
?>
<form class="inline">
    <label>User <select name="user"><?= options(array_column(all('SELECT id, full_name FROM users ORDER BY full_name'), 'full_name', 'id'), $who, 'Everyone') ?></select></label>
    <label>Action <select name="action"><?= options(array_combine($actions, $actions), $action, 'All') ?></select></label>
    <label>From <input type="date" name="start" value="<?= e($start) ?>"></label><label>To <input type="date" name="end" value="<?= e($end) ?>"></label><button>Show</button>
</form>
<?php
table(['Time' => '', 'User' => '', 'Action' => '', 'Record' => '', 'Details' => ''], array_map(fn($a) => [date('d/m/Y H:i:s', strtotime($a['created_at'])), $a['full_name'] ?? '', $a['action'], $a['target'], $a['detail']], array_slice($rows, 0, 100)));
$link = fn($p) => e('audit.php?' . http_build_query(['user' => $who, 'action' => $action, 'start' => $start, 'end' => $end, 'page' => $p]));
echo '<div class="actions">' . ($page > 1 ? '<a href="' . $link($page - 1) . '">Newer</a>' : '') . (count($rows) > 100 ? '<a href="' . $link($page + 1) . '">Older</a>' : '') . '</div>';
page_end();
