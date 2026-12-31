<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['STORES']);
handle_post(['receive' => function () use ($user) {
    receive_stock($user, (int) post('medicine_id'), post('batch'), post('expiry'), post('quantity'), post('supplier'), post('reference'), post('kind') === 'OPENING');
    return ['The stock was added.', 'receive.php'];
}]);
page_start('Receive from supplier', 'Count the medicine first. Enter one batch at a time, exactly as printed on the label.');
?>
<form method="post" class="box">
    <?= form_token('receive') ?>
    <div class="grid">
    <?= choice('Entry', 'kind', ['RECEIPT' => 'Received from supplier', 'OPENING' => 'Opening stock (first count)'], 'RECEIPT', 'required', '') ?>
    <?= choice('Medicine', 'medicine_id', medicine_options()) ?>
    <?= field('Batch number', 'batch', 'text', '', 'required maxlength="40"') ?>
    <?= field('Expiry date', 'expiry', 'date', '', 'required min="' . date('Y-m-d', strtotime('+1 day')) . '"') ?>
    <?= field('Quantity counted', 'quantity', 'number', '', 'required min="1"', 'Count in the unit of issue, for example tablets') ?>
    <?= field('Supplier', 'supplier', 'text', '', 'required maxlength="120"') ?>
    <?= field('Delivery note or invoice number', 'reference', 'text', '', 'required maxlength="60"') ?>
    </div>
    <div class="actions"><button>Add to stock</button></div>
</form>
<h2>Recent receipts</h2>
<?php
table(['Date' => '', 'Medicine' => '', 'Batch' => '', 'Quantity' => 'n', 'Reference' => '', 'By' => ''], array_map(
    fn($r) => [dt($r['occurred_at']), medicine_label($r), $r['number'], $r['quantity'], $r['reference'], $r['full_name']],
    all("SELECT s.*, b.number, m.name, m.strength, m.form, u.full_name FROM stock_movements s JOIN batches b ON b.id = s.batch_id JOIN medicines m ON m.id = s.medicine_id
         JOIN users u ON u.id = s.user_id WHERE s.kind IN ('RECEIPT','OPENING') ORDER BY s.id DESC LIMIT 20")));
page_end();
