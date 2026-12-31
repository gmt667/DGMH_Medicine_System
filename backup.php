<?php
require __DIR__ . '/includes/web.php';
require __DIR__ . '/includes/backup.php';
$user = page_user(['ADMIN']);
handle_post(['backup' => function () use ($user) {
    if (post('passphrase') !== post('repeat')) {
        throw new RuleError('The two passphrases do not match.');
    }
    $content = make_backup(post('passphrase'));
    audit($user, 'Make backup', date('Y-m-d H:i'), n(strlen($content) / 1024) . ' KB');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="dgmh_backup_' . date('Y-m-d_Hi') . '.bak"');
    header('Content-Length: ' . strlen($content));
    echo $content;
    exit;
}]);
page_start('Backup', 'The file holds patient records, so it is encrypted. Keep it on a separate drive, away from the server.');
?>
<form method="post" class="box" data-download>
    <?= form_token('backup') ?>
    <div class="grid">
    <?= field('Passphrase', 'passphrase', 'password', '', 'required minlength="12" autocomplete="new-password"', 'At least 12 characters') . field('Passphrase again', 'repeat', 'password', '', 'required minlength="12" autocomplete="new-password"') ?>
    </div>
    <div class="actions"><button>Download backup</button></div>
</form>
<p><strong>Write the passphrase down and lock it away.</strong> Without it, nobody can open the backup. The README explains how to restore and how to schedule a daily backup.</p>
<h2>Recent backups</h2>
<?php
table(['Date' => '', 'By' => '', 'Size' => ''], array_map(fn($a) => [dt($a['created_at']), $a['full_name'] ?? 'Scheduled', $a['detail']],
    all("SELECT a.*, u.full_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.action = 'Make backup' ORDER BY a.id DESC LIMIT 20")), 'No backup has been made yet.');
page_end();
