<?php
require __DIR__ . '/includes/web.php';
$user = page_user(COUNTER_ROLES);
handle_post(['return' => function () use ($user) {
    $id = return_to_store($user, (int) post('batch_id'), post('quantity'), post('reason'));
    return ['The return is in transit. The main store must count it.', "voucher.php?id=$id"];
}]);
page_start('Return medicine to the main store', 'Use this for unused stock. Medicine brought back by a patient is recorded on the prescription instead.');
?>
<form method="post" class="box">
    <?= form_token('return') ?>
    <div class="grid">
    <?= choice('Batch', 'batch_id', batch_options((int) $user['location_id'])) ?>
    <?= field('Quantity', 'quantity', 'number', '', 'required min="1"') ?>
    <?= field('Reason', 'reason', 'text', '', 'required maxlength="250"') ?>
    </div>
    <div class="actions"><button>Send back</button></div>
</form>
<?php page_end();
