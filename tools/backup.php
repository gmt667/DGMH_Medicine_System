<?php
// Daily backup, run by Windows Task Scheduler or cron:
//   php tools/backup.php FOLDER
// The passphrase is read from the environment variable DGMH_BACKUP_KEY.
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../includes/backup.php';
$folder = $argv[1] ?? '';
$key = getenv('DGMH_BACKUP_KEY') ?: '';
if (!is_dir($folder) || $key === '') {
    fwrite(STDERR, "Usage: php tools/backup.php FOLDER   (set DGMH_BACKUP_KEY first)\n");
    exit(1);
}
try {
    $content = make_backup($key);
    $path = rtrim($folder, '/\\') . DIRECTORY_SEPARATOR . 'dgmh_backup_' . date('Y-m-d_His') . '.bak';
    if (file_put_contents($path, $content) !== strlen($content)) {
        throw new RuleError("Could not write $path");
    }
    audit(null, 'Make backup', date('Y-m-d H:i'), round(strlen($content) / 1024) . ' KB');
    echo "Saved $path\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
