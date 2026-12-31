<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['PHARMACIST']);
$id = get_int('id');
$row = $id ? one('SELECT * FROM medicines WHERE id = ?', [$id]) : null;
if ($id && !$row) {
    not_found('medicine');
}
handle_post(['save' => function () use ($user, $id) {
    save_medicine($user, $id, $_POST);
    return ['The medicine was saved.', 'medicines.php'];
}]);
$row ??= ['code' => '', 'name' => '', 'strength' => '', 'form' => '', 'unit' => '', 'reorder_level' => 0, 'min_months' => '1.0', 'is_active' => 1];
page_start($id ? 'Change medicine' : 'Medicines', 'Ask DGMH for the national product codes so that both records use the same code.');
?>
<form method="post" class="box">
    <?= form_token('save') ?>
    <div class="grid">
    <?= field('Code', 'code', 'text', $row['code'], 'required maxlength="20"') . field('Name', 'name', 'text', $row['name'], 'required maxlength="120"') . field('Strength', 'strength', 'text', $row['strength'], 'maxlength="40"')
        . field('Form', 'form', 'text', $row['form'], 'required maxlength="40"', 'For example tablet or vial') . field('Unit of issue', 'unit', 'text', $row['unit'], 'required maxlength="20"', 'The smallest unit counted')
        . field('Reorder level, all locations together', 'reorder_level', 'number', $row['reorder_level'], 'required min="0"') . field('Minimum months of stock', 'min_months', 'text', $row['min_months'], 'required inputmode="decimal"') ?>
    </div>
    <label class="check"><input type="checkbox" name="is_active" value="1"<?= $row['is_active'] ? ' checked' : '' ?>>In use</label>
    <div class="actions"><button><?= $id ? 'Save changes' : 'Add medicine' ?></button></div>
</form>
<?php
table(['Code' => '', 'Medicine' => '', 'Unit' => '', 'Reorder level' => 'n', 'Minimum months' => 'n', 'In use' => ''], array_map(fn($m) => [link_to("medicines.php?id={$m['id']}", $m['code']), medicine_label($m), $m['unit'], $m['reorder_level'], $m['min_months'], $m['is_active'] ? 'Yes' : 'No'], all('SELECT * FROM medicines ORDER BY name, strength')));
page_end();
