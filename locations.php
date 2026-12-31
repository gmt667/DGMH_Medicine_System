<?php
require __DIR__ . '/includes/web.php';
$user = page_user(['ADMIN']);
$id = get_int('id');
$row = $id ? one('SELECT * FROM locations WHERE id = ?', [$id]) : null;
if ($id && !$row) {
    not_found('location');
}
handle_post(['save' => function () use ($user, $id) {
    save_location($user, $id, $_POST);
    return ['The location was saved.', 'locations.php'];
}]);
$row ??= ['code' => '', 'name' => '', 'kind' => '', 'is_active' => 1];
page_start($id ? 'Change location' : 'Locations');
?>
<form method="post" class="box">
    <?= form_token('save') ?>
    <div class="grid">
    <?= field('Code', 'code', 'text', $row['code'], 'required maxlength="12"') . field('Name', 'name', 'text', $row['name'], 'required maxlength="100"') . choice('Type', 'kind', PLACE_NAMES, $row['kind']) ?>
    </div>
    <label class="check"><input type="checkbox" name="is_active" value="1"<?= $row['is_active'] ? ' checked' : '' ?>>In use</label>
    <div class="actions"><button><?= $id ? 'Save changes' : 'Add location' ?></button></div>
</form>
<?php
table(['Code' => '', 'Name' => '', 'Type' => '', 'In use' => ''], array_map(fn($l) => [link_to("locations.php?id={$l['id']}", $l['code']), $l['name'], PLACE_NAMES[$l['kind']], $l['is_active'] ? 'Yes' : 'No'], all('SELECT * FROM locations ORDER BY kind, name')));
page_end();
