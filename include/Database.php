<?php
/**
 * Thin static wrapper over PDO.
 *
 * Never instantiated.  Every method takes an SQL string and an array of
 * parameters; nothing in this application builds SQL by concatenating values,
 * so parameters are the only route by which data reaches a query.
 */
class Database
{
    private static ?PDO $pdo = null;


    public static function connect(string $dsn, string $user, string $password): void
    {
        self::$pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
    }


    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            throw new RuntimeException('Database::connect() has not been called');
        }
        return self::$pdo;
    }


    /**
     * Run a statement and return it.  The workhorse the others delegate to.
     */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }


    /**
     * First matching row, or null.
     */
    public static function fetchOne(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }


    /**
     * All matching rows.
     */
    public static function fetchAll(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }


    /**
     * First column of the first row, or null.
     */
    public static function fetchColumn(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }


    /**
     * All values of the first column, as a flat array.
     */
    public static function fetchList(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll(PDO::FETCH_COLUMN, 0);
    }


    /**
     * Rows keyed by their first column, value being the second.
     */
    public static function fetchPairs(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll(PDO::FETCH_KEY_PAIR);
    }


    /**
     * Execute and return the number of affected rows.
     */
    public static function execute(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }


    /**
     * Insert an associative array of column => value, returning the new id.
     *
     * The column names come from the calling code, never from user input, and
     * are back-quoted; the values are always bound.
     */
    public static function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $sql = 'INSERT INTO `' . $table . '` (`' . implode('`, `', $columns) . '`) VALUES ('
             . implode(', ', array_fill(0, count($columns), '?')) . ')';
        self::run($sql, array_values($data));
        return (int) self::pdo()->lastInsertId();
    }


    /**
     * Update an associative array of column => value against a WHERE clause.
     * $where is written by the caller, with its own placeholders in $params.
     */
    public static function update(string $table, array $data, string $where, array $params = []): int
    {
        $sets = [];
        foreach (array_keys($data) as $column) {
            $sets[] = '`' . $column . '` = ?';
        }
        $sql = 'UPDATE `' . $table . '` SET ' . implode(', ', $sets) . ' WHERE ' . $where;
        return self::execute($sql, array_merge(array_values($data), $params));
    }


    /**
     * COUNT(*) over a table with an optional WHERE clause.
     */
    public static function count(string $table, string $where = '1', array $params = []): int
    {
        return (int) self::fetchColumn('SELECT COUNT(*) FROM `' . $table . '` WHERE ' . $where, $params);
    }


    /**
     * Whether any row matches.
     */
    public static function exists(string $table, string $where, array $params = []): bool
    {
        return self::count($table, $where, $params) > 0;
    }


    /**
     * Run a closure inside a transaction, rolling back if it throws.
     */
    public static function transaction(callable $work): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
