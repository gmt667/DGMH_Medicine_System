<?php
// Encrypted backup of every table. The file is useless without its passphrase.

require_once __DIR__ . '/services.php';

const BACKUP_MARK = "DGMHBACKUP1\n";
const BACKUP_TABLES = ['locations', 'users', 'medicines', 'batches', 'vouchers', 'voucher_lines', 'voucher_allocations', 'discrepancy_resolutions',
    'patients', 'prescriptions', 'prescription_lines', 'handovers', 'dispensings', 'unmet_requests', 'patient_returns', 'stock_movements',
    'adjustments', 'review_items', 'audit_log', 'sequences'];

function backup_key(string $passphrase, string $salt): string
{
    return hash_pbkdf2('sha256', $passphrase, $salt, 200000, 32, true);
}

function make_backup(string $passphrase): string
{
    if (mb_strlen($passphrase) < 12) {
        throw new RuleError('Use a backup passphrase of at least 12 characters.');
    }
    // One consistent picture of all tables, even while people are working.
    db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $data = transaction(function () {
        $data = ['made_at' => now(), 'tables' => []];
        foreach (BACKUP_TABLES as $table) {
            $data['tables'][$table] = all("SELECT * FROM $table");
        }
        return $data;
    });
    $plain = gzencode(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 6);
    $salt = random_bytes(16);
    $iv = random_bytes(12);
    $secret = openssl_encrypt($plain, 'aes-256-gcm', backup_key($passphrase, $salt), OPENSSL_RAW_DATA, $iv, $tag);
    return BACKUP_MARK . $salt . $iv . $tag . $secret;
}

/** Returns the number of rows restored. The database must have no users yet. */
function restore_backup(string $content, string $passphrase): int
{
    $at = strlen(BACKUP_MARK);
    if (!str_starts_with($content, BACKUP_MARK) || strlen($content) < $at + 44) {
        throw new RuleError('This is not a DGMH backup file.');
    }
    $plain = openssl_decrypt(substr($content, $at + 44), 'aes-256-gcm', backup_key($passphrase, substr($content, $at, 16)), OPENSSL_RAW_DATA,
        substr($content, $at + 16, 12), substr($content, $at + 28, 16));
    if ($plain === false) {
        throw new RuleError('The passphrase is wrong, or the file is damaged.');
    }
    if (val('SELECT COUNT(*) FROM users') > 0) {
        throw new RuleError('This database already has data. Restore into an empty database.');
    }
    $data = json_decode(gzdecode($plain), true, 512, JSON_THROW_ON_ERROR);
    return transaction(function () use ($data) {
        $count = 0;
        foreach (BACKUP_TABLES as $table) {
            // Table names come from the list above, not from the file.
            foreach ($data['tables'][$table] ?? [] as $row) {
                foreach (array_keys($row) as $column) {
                    if (!preg_match('/^[a-z_]+$/', $column)) {
                        throw new RuleError('The backup file has an unexpected format.');
                    }
                }
                insert($table, $row);
                $count++;
            }
        }
        return $count;
    });
}
