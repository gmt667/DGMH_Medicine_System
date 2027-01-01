<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST', 'STORES', 'DISPENSER', 'NURSE', 'RECEIVER', 'MANAGER']);
$id = get_int('id') ?? 0;
$voucher = one('SELECT v.*, s.name AS source, d.name AS destination, a.full_name AS requester, b.full_name AS approver, c.full_name AS issuer, r.full_name AS receiver
    FROM vouchers v JOIN locations s ON s.id = v.source_id JOIN locations d ON d.id = v.destination_id JOIN users a ON a.id = v.requested_by
    LEFT JOIN users b ON b.id = v.approved_by LEFT JOIN users c ON c.id = v.issued_by LEFT JOIN users r ON r.id = v.received_by WHERE v.id = ?', [$id]);
if (!$voucher || (!sees_everything($user) && !in_array($user['location_id'], [$voucher['source_id'], $voucher['destination_id']]))) {
    not_found('voucher');
}
$here = "voucher.php?id=$id";
handle_post([
    'approve' => function () use ($user, $id, $here) {
        approve_voucher($user, $id, post_list('approved'), post('note'));
        return ['The voucher was approved.', $here];
    },
    'reject' => function () use ($user, $id, $here) {
        reject_voucher($user, $id, post('note'));
        return ['The voucher was rejected.', $here];
    },
    'withdraw' => function () use ($user, $id, $here) {
        withdraw_request($user, $id, post('note'));
        return ['The request was withdrawn.', $here];
    },
    'issue' => function () use ($user, $id, $here) {
        issue_voucher($user, $id, post('collected_by'));
        return ['The medicine was issued. It stays in transit until the receiver counts it.', $here];
    },
    'receive' => function () use ($user, $id, $here) {
        receive_voucher($user, $id, post_list('counted'));
        return ['Your count was saved and added to stock.', $here];
    },
    'resolve' => function () use ($user, $here) {
        resolve_discrepancy($user, (int) post('allocation'), post('outcome'), post('quantity'), post('note'));
        return ['The explanation was saved.', $here];
    },
]);
$lines = voucher_lines($id);
$parts = voucher_allocations($id);
$status = $voucher['status'];
$isReturn = $voucher['kind'] === 'RETURN';
$own = $voucher['requested_by'] == $user['id'];
page_start($voucher['number'], $isReturn ? 'Return to the main store' : 'Requisition and Issue Voucher');
?>
<p><?= badge($status) ?></p>
<dl class="facts">
    <div><dt>From</dt><dd><?= e($voucher['source']) ?></dd></div>
    <div><dt>To</dt><dd><?= e($voucher['destination']) ?></dd></div>
    <div><dt>Prepared by</dt><dd><?= e($voucher['requester']) ?><br><?= dt($voucher['requested_at']) ?></dd></div>
    <?php if ($voucher['approver']): ?><div><dt><?= $status !== 'REJECTED' ? 'Approved by' : ($voucher['approved_by'] == $voucher['requested_by'] ? 'Withdrawn by' : 'Rejected by') ?></dt><dd><?= e($voucher['approver']) ?><br><?= dt($voucher['approved_at']) ?></dd></div><?php endif ?>
    <?php if ($voucher['issuer']): ?><div><dt>Issued by</dt><dd><?= e($voucher['issuer']) ?><br><?= dt($voucher['issued_at']) ?></dd></div><?php endif ?>
    <?php if ($voucher['collected_by']): ?><div><dt>Collected by</dt><dd><?= e($voucher['collected_by']) ?></dd></div><?php endif ?>
    <?php if ($voucher['receiver']): ?><div><dt>Counted by</dt><dd><?= e($voucher['receiver']) ?><br><?= dt($voucher['received_at']) ?></dd></div><?php endif ?>
    <?php if ($voucher['paper_number']): ?><div><dt>Paper RIV</dt><dd><?= e($voucher['paper_number']) ?></dd></div><?php endif ?>
</dl>
<?php
foreach (['comments' => 'Comments', 'decision_note' => 'Decision note'] as $key => $title) {
    if ($voucher[$key]) {
        echo "<p><strong>$title:</strong> " . e($voucher[$key]) . '</p>';
    }
}
if ($status === 'REQUESTED' && $user['role'] === 'PHARMACIST' && !$own) {
    $store = (int) $voucher['source_id'];
    $approved = post_list('approved');
    echo '<form method="post" class="box">' . form_token('approve');
    table(['Medicine' => '', 'Unit' => '', 'Balance at requester' => 'n', 'Usable in main store' => 'n', 'Requested' => 'n', 'Approve' => 'n'], array_map(fn($l) => [
        $l['label'], $l['unit'], $l['stock_balance'], usable_stock($store, (int) $l['medicine_id']), $l['requested'],
        html('<input type="number" min="0" max="' . $l['requested'] . '" name="approved[' . $l['id'] . ']" aria-label="Approve ' . e($l['label']) . '" required value="' . e($approved[$l['id']] ?? $l['requested']) . '">'),
    ], $lines));
    echo field('Note (required if you reject)', 'note', 'text', '', 'maxlength="250"') . '<div class="actions"><button>Approve</button><button name="action" value="reject" class="danger" data-confirm="Reject this request?">Reject</button></div></form>';
} elseif (!$parts) {
    table(['Medicine' => '', 'Unit' => '', 'Balance at requester' => 'n', 'Requested' => 'n', 'Approved' => 'n'], array_map(fn($l) => [$l['label'], $l['unit'], $l['stock_balance'], $l['requested'], $l['approved'] ?? ''], $lines));
}
if ($status === 'REQUESTED' && $own) {
    echo '<form method="post" class="box">' . form_token('withdraw') . field('Reason for withdrawing this request', 'note', 'text', '', 'required maxlength="200"')
        . '<div class="actions"><button class="danger" data-confirm="Withdraw this request?">Withdraw request</button></div></form>';
}
if ($status === 'APPROVED' && $user['role'] === 'STORES') {
    echo '<h2>Batches to pick</h2><p class="note">These batches expire first. Take exactly these quantities.</p>';
    $rows = [];
    foreach ($lines as $l) {
        $pick = fefo((int) $voucher['source_id'], (int) $l['medicine_id'], (int) $l['approved']);
        foreach ($pick['plan'] as $p) {
            $rows[] = [$l['label'], $p['batch']['number'], d($p['batch']['expiry_date']), $p['quantity']];
        }
        if ($pick['short']) {
            $rows[] = [$l['label'], html('<span class="strong">Not enough stock</span>'), '', html('<span class="strong">Short by ' . n($pick['short']) . '</span>')];
        }
    }
    table(['Medicine' => '', 'Batch' => '', 'Expires' => '', 'Quantity' => 'n'], $rows);
    echo '<form method="post" class="box">' . form_token('issue') . field('Collected by (name)', 'collected_by', 'text', '', 'required maxlength="100"') . '<div class="actions"><button>Issue medicine</button></div></form>';
}
if ($parts) {
    $counting = $status === 'TRANSIT' && $user['location_id'] == $voucher['destination_id'] && in_array($user['role'], $isReturn ? ['STORES'] : COUNTER_ROLES, true) && $voucher['issued_by'] != $user['id'];
    if ($counting) {
        $typed = post_list('counted');
        echo '<h2>Count what arrived</h2><form method="post" class="box">' . form_token('receive')
            . '<p>Count the medicine before you type. Enter what you find, even if it is different from the quantity issued.</p>';
        table(['Medicine' => '', 'Batch' => '', 'Expires' => '', 'Issued' => 'n', 'You counted' => 'n'], array_map(fn($a) => [
            $a['label'], $a['batch_number'], d($a['expiry_date']), $a['issued'],
            html('<input type="number" min="0" name="counted[' . $a['id'] . ']" aria-label="Counted ' . e($a['label'] . ' batch ' . $a['batch_number']) . '" required value="' . e($typed[$a['id']] ?? '') . '">'),
        ], $parts));
        echo '<div class="actions"><button>Save my count</button></div></form>';
    } else {
        echo '<h2>Issued and received</h2>';
        table(['Medicine' => '', 'Batch' => '', 'Expires' => '', 'Issued' => 'n', 'Received' => 'n', 'Explained' => 'n', 'Outstanding' => 'n'], array_map(fn($a) => [
            $a['label'], $a['batch_number'], d($a['expiry_date']), $a['issued'], $a['received'] ?? 'Not counted', $a['resolved'] ?: '',
            html(($a['outstanding'] ? '<span class="strong">' : '<span>') . n($a['outstanding']) . '</span>'),
        ], $parts));
    }
    if ($status === 'DISCREPANCY' && $user['role'] === 'PHARMACIST') {
        echo '<h2>Explain the difference</h2><p class="note">Find out what happened before you choose. You can explain part of a difference now and the rest later.</p>';
        foreach (array_filter($parts, fn($a) => $a['outstanding'] !== 0) as $a) {
            $choices = $a['outstanding'] < 0 ? ['UNDER_ISSUED' => OUTCOMES['UNDER_ISSUED']] : array_diff_key(OUTCOMES, ['UNDER_ISSUED' => 1]);
            echo '<form method="post" class="box">' . form_token('resolve') . '<input type="hidden" name="allocation" value="' . $a['id'] . '"><strong>' . e("{$a['label']}, batch {$a['batch_number']}: ")
                . n(abs($a['outstanding'])) . ($a['outstanding'] < 0 ? ' more than issued' : ' missing') . '</strong><div class="inline"><label>What happened<select name="outcome" required>' . options($choices)
                . '</select></label><label>Quantity<input type="number" name="quantity" min="1" max="' . abs($a['outstanding']) . '" value="' . abs($a['outstanding']) . '" required></label><label>Explanation<input name="note" required maxlength="250"></label><button>Save</button></div></form>';
        }
    }
    $history = all('SELECT r.*, u.full_name, b.number FROM discrepancy_resolutions r JOIN voucher_allocations a ON a.id = r.allocation_id JOIN voucher_lines vl ON vl.id = a.line_id
        JOIN batches b ON b.id = a.batch_id JOIN users u ON u.id = r.user_id WHERE vl.voucher_id = ? ORDER BY r.id', [$id]);
    if ($history) {
        echo '<h2>Explanations</h2>';
        table(['Date' => '', 'Batch' => '', 'What happened' => '', 'Quantity' => 'n', 'Note' => '', 'By' => ''], array_map(fn($h) => [dt($h['created_at']), $h['number'], OUTCOMES[$h['outcome']], $h['quantity'], $h['note'], $h['full_name']], $history));
    }
}
echo '<div class="actions"><button type="button" class="second" data-print>Print</button></div>';
page_end();
