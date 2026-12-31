<?php
require __DIR__ . '/includes/web.php';
$user = page_user(COUNTER_ROLES);
handle_post(['request' => function () use ($user) {
    $id = request_medicine($user, posted_rows(), post('paper_number'), post('comments'));
    return ['The request was sent for approval.', "voucher.php?id=$id"];
}]);
page_start('Request medicine', 'This replaces the requisition half of the paper RIV. The system adds your current balance.');
?>
<form method="post" class="box">
    <?= form_token('request') ?>
    <?= medicine_rows('Quantity') ?>
    <div class="grid">
    <?= field('Paper RIV number, if one was used', 'paper_number', 'text', '', 'maxlength="30"') ?>
    <?= field('Comments', 'comments', 'text', '', 'maxlength="250"') ?>
    </div>
    <div class="actions"><button>Send request</button></div>
</form>
<?php
$low = array_filter(consumption(one('SELECT * FROM locations WHERE id = ?', [$user['location_id']])), fn($m) => $m['low']);
echo '<h2>Low stock at your location</h2>';
table(['Medicine' => '', 'Usable stock' => 'n', 'Suggested order' => 'n'], array_map(fn($m) => [$m['label'], $m['stock'], $m['suggested'] ?: ''], $low), 'No medicine is low.');
page_end();
