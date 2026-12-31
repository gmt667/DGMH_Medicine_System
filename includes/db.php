<?php
// Database helpers. Every query uses prepared statements.

require_once __DIR__ . '/../config.php';

/** A stock rule was broken. The message is written for the user. */
class RuleError extends Exception {}

/** The user's role or location does not permit the action. */
class NotAllowed extends RuleError {}

function connect(bool $withDatabase = true): PDO
{
    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=utf8mb4';
    if ($withDatabase) {
        $dsn .= ';dbname=' . DB_NAME;
    }
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+02:00'");
    $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE'");
    // After waiting for a lock, a query must see what the other user just saved.
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return $pdo;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = connect();
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function one(string $sql, array $params = []): ?array
{
    return q($sql, $params)->fetch() ?: null;
}

function val(string $sql, array $params = [])
{
    $value = q($sql, $params)->fetchColumn();
    return $value === false ? null : $value;
}

/** Table and column names come only from the program, never from the user. */
function insert(string $table, array $data): int
{
    $columns = implode(', ', array_keys($data));
    $marks = implode(', ', array_fill(0, count($data), '?'));
    q("INSERT INTO $table ($columns) VALUES ($marks)", array_values($data));
    return (int) db()->lastInsertId();
}

function update(string $table, int $id, array $data): void
{
    $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($data)));
    q("UPDATE $table SET $set WHERE id = ?", [...array_values($data), $id]);
}

/**
 * Run a function as one transaction: everything is saved or nothing is.
 * Inside another transaction, a savepoint gives the same protection.
 */
function transaction(callable $work)
{
    static $depth = 0;
    if (db()->inTransaction()) {
        $point = 'step_' . ++$depth;
        db()->exec("SAVEPOINT $point");
        try {
            return $work();
        } catch (Throwable $error) {
            // A deadlock has already ended the whole transaction.
            if (db()->inTransaction() && !($error instanceof PDOException && ($error->errorInfo[1] ?? 0) === 1213)) {
                db()->exec("ROLLBACK TO SAVEPOINT $point");
            }
            throw $error;
        } finally {
            $depth--;
        }
    }
    for ($attempt = 1; ; $attempt++) {
        db()->beginTransaction();
        try {
            $result = $work();
            db()->commit();
            return $result;
        } catch (Throwable $error) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            // 1213 = deadlock, 1205 = lock wait. Trying again is safe.
            $code = $error instanceof PDOException ? ($error->errorInfo[1] ?? 0) : 0;
            if (in_array($code, [1205, 1213], true) && $attempt < 3) {
                usleep(50000 * $attempt);
                continue;
            }
            throw $error;
        }
    }
}

/**
 * Run a .sql file. Comments use "--" and each statement ends a line with ";".
 * Returns false if the server refused the triggers. Some hosts do not allow
 * them; the administrator's dashboard then shows a warning.
 */
function run_sql_file(PDO $pdo, string $path): bool
{
    $complete = true;
    $sql = preg_replace('/^--.*$/m', '', file_get_contents($path));
    foreach (preg_split('/;\s*$/m', $sql) as $statement) {
        if (trim($statement) !== '') {
            try {
                $pdo->exec($statement);
            } catch (PDOException $error) {
                // 1044, 1142, 1227, 1419: this account may not create triggers.
                if (!str_starts_with(ltrim($statement), 'CREATE TRIGGER') || !in_array($error->errorInfo[1] ?? 0, [1044, 1142, 1227, 1419], true)) {
                    throw $error;
                }
                $complete = false;
            }
        }
    }
    return $complete;
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function today(): string
{
    return date('Y-m-d');
}
