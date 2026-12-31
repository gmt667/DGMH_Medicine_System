<?php
require __DIR__ . '/includes/web.php';
$user = page_user([...COUNTER_ROLES, 'STORES']);
handle_post([
    'count' => function () use ($user) {
        $row = one('SELECT * FROM adjustments WHERE id = ?', [record_count($user, (int) post('batch_id'), post('counted'), post('reason'))]);
        return [$row['quantity'] == 0 ? 'Your count matches the system.' : 'Your count is different from the system by ' . n($row['quantity']) . '. A pharmacist will review it.', 'counts.php'];
    },
    'loss' => function () use ($user) {
        record_loss($user, (int) post('batch_id'), post('quantity'), post('reason'));
        return ['The loss was sent for approval. Stock changes after approval.', 'counts.php'];
    },
    'approve' => function () use ($user) {
        decide_adjustment($user, (int) post('id'), true, post('note'));
        return ['Approved. The stock card was updated.', 'counts.php'];
    },
    'reject' => function () use ($user) {
        decide_adjustment($user, (int) post('id'), false, post('note'));
        return ['Rejected. Stock did not change.', 'counts.php'];
    },
]);
page_start('Counts and losses', 'A second person approves every difference. The system does not show its balance while you count.');
if ($user['location_id']) {
    $all = batch_options((int) $user['location_id'], true);
    $action = post('action');
    ?>
    <div class="grid">
    <form method="post" class="box"><h2>Enter a physical count</h2>
        <?= form_token('count') ?>
        <div class="field"><label for="c1">Batch</label><select id="c1" name="batch_id" required><?= options($all, $action === 'count' ? old('batch_id') : '') ?></select></div>
        <div class="field"><label for="c2">Quantity on the shelf</label><input id="c2" type="number" min="0" name="counted" required value="<?= e(old('counted')) ?>"></div>
        <div class="field"><label for="c3">Reason for counting</label><input id="c3" name="reason" maxlength="250" required value="<?= e($action === 'count' ? old('reason') : 'Monthly count') ?>"></div>
        <div class="actions"><button>Save count</button></div>
    </form>
    <form method="post" class="box"><h2>Report a loss or damage</h2>
        <?= form_token('loss') ?>
        <div class="field"><label for="l1">Batch</label><select id="l1" name="batch_id" required><?= options(batch_options((int) $user['location_id']), $action === 'loss' ? old('batch_id') : '') ?></select></div>
        <div class="field"><label for="l2">Quantity lost</label><input id="l2" type="number" min="1" name="quantity" required value="<?= e(old('quantity')) ?>"></div>
        <div class="field"><label for="l3">What happened</label><input id="l3" name="reason" maxlength="250" required value="<?= e($action === 'loss' ? old('reason') : '') ?>"></div>
        <div class="actions"><button>Send for approval</button></div>
    </form>
    </div>
    <?php
}
$everywhere = $user['role'] === 'PHARMACIST';
$sql = 'SELECT a.*, l.name AS location, b.number AS batch_number, m.name, m.strength, m.form, u.full_name, x.full_name AS decider FROM adjustments a JOIN locations l ON l.id = a.location_id
    JOIN batches b ON b.id = a.batch_id JOIN medicines m ON m.id = b.medicine_id JOIN users u ON u.id = a.requested_by LEFT JOIN users x ON x.id = a.decided_by WHERE '
    . ($everywhere ? '1 = 1' : 'a.location_id = ' . (int) $user['location_id']);
$pending = all("$sql AND a.status = 'PENDING' ORDER BY a.id");
echo '<h2>Waiting for approval</h2>';
table(['Number' => '', 'Location' => '', 'Medicine and batch' => '', 'System' => 'n', 'Counted' => 'n', 'Change' => 'n', 'Reason' => '', 'By' => '', 'Decision' => ''], array_map(function ($a) use ($user) {
    $form = 'Waiting for a pharmacist';
    if ($user['role'] === 'PHARMACIST') {
        $form = $a['requested_by'] == $user['id'] ? 'Another pharmacist must decide' : '<form method="post" class="inline">' . form_token('approve') . '<input type="hidden" name="id" value="' . $a['id']
            . '"><input name="note" aria-label="Note" placeholder="Note or reason" maxlength="250"><button>Approve</button><button name="action" value="reject" class="danger">Reject</button></form>';
    }
    return [$a['number'], $a['location'], medicine_label($a) . ', ' . $a['batch_number'], $a['system_quantity'], $a['counted'] ?? '', html('<span class="strong">' . n($a['quantity']) . '</span>'), $a['reason'], $a['full_name'] . ', ' . dt($a['requested_at']), html($form)];
}, $pending), 'Nothing is waiting.');
echo '<h2>Recent decisions</h2>';
table(['Number' => '', 'Location' => '', 'Medicine and batch' => '', 'Change' => 'n', 'Reason' => '', 'Result' => '', 'Decided by' => ''], array_map(fn($a) => [
    $a['number'], $a['location'], medicine_label($a) . ', ' . $a['batch_number'], $a['quantity'], $a['reason'], html(badge($a['status'] === 'APPROVED' ? 'CLOSED' : $a['status']) . ' ' . e($a['decision_note'])), $a['decider'] ?? '',
], all("$sql AND a.status <> 'PENDING' ORDER BY a.id DESC LIMIT 30")));
page_end();
