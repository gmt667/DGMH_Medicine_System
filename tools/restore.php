<?php
// Restore a backup into a new, empty database:
//   php tools/restore.php FILE
// Set DB_NAME in config.php to a new name first, so nothing is overwritten.
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../includes/backup.php';
$path = $argv[1] ?? '';
if (!is_file($path)) {
    fwrite(STDERR, "Usage: php tools/restore.php FILE\n");
    exit(1);
}
$key = getenv('DGMH_BACKUP_KEY') ?: '';
if ($key === '') {
    echo 'Passphrase: ';
    $key = trim((string) fgets(STDIN));
}
try {
    $server = connect(false);
    $server->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', DB_NAME) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    if (!db()->query("SHOW TABLES LIKE 'users'")->fetch()) {
        run_sql_file(db(), __DIR__ . '/../sql/schema.sql');
    }
    echo restore_backup(file_get_contents($path), $key) . ' records restored into ' . DB_NAME . ".\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
