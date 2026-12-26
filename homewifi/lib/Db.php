<?php
/**
 * THENASHARA Home WiFi — tiny DB façade.
 *
 * Two drivers, one API:
 *   - sqlite  : PHP ext/sqlite3 (used by the sandbox, tests, demo server)
 *   - pdo     : PDO MySQL (used inside PHPNuxBill via ORM::get_db())
 *
 * Every query uses positional "?" placeholders so the engine SQL stays portable.
 */

namespace HW;

class Db
{
    private string $driver;
    /** @var \SQLite3|null */
    private $sqlite = null;
    /** @var \PDO|null */
    private $pdo = null;
    public int $queryCount = 0;

    private function __construct(string $driver)
    {
        $this->driver = $driver;
    }

    public static function sqlite(string $file): Db
    {
        $db = new Db('sqlite');
        $db->sqlite = new \SQLite3($file);
        $db->sqlite->busyTimeout(5000);
        $db->sqlite->exec('PRAGMA foreign_keys = ON');
        return $db;
    }

    public static function pdo(\PDO $pdo): Db
    {
        $db = new Db('pdo');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->pdo = $pdo;
        return $db;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    /** Run schema file(s). */
    public function migrate(string $sqlFile): void
    {
        $sql = file_get_contents($sqlFile);
        if ($sql === false) {
            throw new \RuntimeException("schema not readable: $sqlFile");
        }
        if ($this->driver === 'sqlite') {
            $this->sqlite->exec($sql);
            return;
        }
        foreach (preg_split('/;\s*\n/', $sql) as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '' || str_starts_with($stmt, '--') || str_starts_with($stmt, 'PRAGMA')) {
                continue;
            }
            $this->pdo->exec($stmt);
        }
    }

    private function bind($stmtObj, array $params): void
    {
        $i = 1;
        foreach ($params as $v) {
            if ($this->driver === 'sqlite') {
                $type = is_int($v) ? SQLITE3_INTEGER : (is_float($v) ? SQLITE3_FLOAT : SQLITE3_TEXT);
                $stmtObj->bindValue($i, $v, $type);
            } else {
                $type = is_int($v) ? \PDO::PARAM_INT : \PDO::PARAM_STR;
                $stmtObj->bindValue($i, $v, $type);
            }
            $i++;
        }
    }

    /** @return array<int,array<string,mixed>> */
    public function all(string $sql, array $params = []): array
    {
        $this->queryCount++;
        $rows = [];
        if ($this->driver === 'sqlite') {
            $stmt = $this->sqlite->prepare($sql);
            $this->bind($stmt, $params);
            $res = $stmt->execute();
            while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
                $rows[] = $row;
            }
            $stmt->close();
            return $rows;
        }
        $stmt = $this->pdo->prepare($sql);
        $this->bind($stmt, $params);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $rows = $this->all($sql, $params);
        return $rows[0] ?? null;
    }

    public function scalar(string $sql, array $params = [])
    {
        $row = $this->one($sql, $params);
        if ($row === null) {
            return null;
        }
        return array_values($row)[0];
    }

    public function exec(string $sql, array $params = []): bool
    {
        $this->queryCount++;
        if ($this->driver === 'sqlite') {
            $stmt = $this->sqlite->prepare($sql);
            $this->bind($stmt, $params);
            $ok = $stmt->execute();
            $stmt->close();
            return (bool)$ok;
        }
        $stmt = $this->pdo->prepare($sql);
        $this->bind($stmt, $params);
        return $stmt->execute();
    }

    public function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')';
        $this->exec($sql, array_values($row));
        if ($this->driver === 'sqlite') {
            return (int)$this->sqlite->lastInsertRowID();
        }
        return (int)$this->pdo->lastInsertId();
    }

    public function update(string $table, array $row, string $where, array $whereParams = []): bool
    {
        $sets = [];
        $vals = [];
        foreach ($row as $k => $v) {
            $sets[] = $k . ' = ?';
            $vals[] = $v;
        }
        $sql = 'UPDATE ' . $table . ' SET ' . implode(',', $sets) . ' WHERE ' . $where;
        return $this->exec($sql, array_merge($vals, $whereParams));
    }

    /** Serialise changes; SQLite3 supports BEGIN IMMEDIATE, MySQL plain transaction. */
    public function begin(): void
    {
        $this->driver === 'sqlite' ? $this->sqlite->exec('BEGIN IMMEDIATE') : $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->driver === 'sqlite' ? $this->sqlite->exec('COMMIT') : $this->pdo->commit();
    }

    public function rollback(): void
    {
        $this->driver === 'sqlite' ? $this->sqlite->exec('ROLLBACK') : $this->pdo->rollBack();
    }
}
