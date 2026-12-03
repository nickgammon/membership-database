<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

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
        $id = (int) self::pdo()->lastInsertId();

        if (ChangeLog::watching($table)) {
            // Read the row back rather than logging $data: the snapshot then
            // includes the new id and whatever the column defaults supplied,
            // so it reads the same as every other snapshot of that table.
            ChangeLog::record($table, 'insert', null, self::rowOrData($table, $id, $data));
        }
        return $id;
    }


    /**
     * The same, but quietly doing nothing if the row is already there.
     *
     * For the composite-keyed link tables, where re-running a script must not
     * fail on a duplicate.  Returns whether a row was actually added, because
     * "already there" is not a change and must not be logged as one.
     */
    public static function insertIgnore(string $table, array $data): bool
    {
        $columns = array_keys($data);
        $sql = 'INSERT IGNORE INTO `' . $table . '` (`' . implode('`, `', $columns) . '`) VALUES ('
             . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $added = self::run($sql, array_values($data))->rowCount() > 0;

        if ($added && ChangeLog::watching($table)) {
            ChangeLog::record($table, 'insert', null,
                              self::rowOrData($table, (int) self::pdo()->lastInsertId(), $data));
        }
        return $added;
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

        if (!ChangeLog::watching($table)) {
            return self::execute($sql, array_merge(array_values($data), $params));
        }

        // Read the rows first, because afterwards there is no way to know what
        // they held.  One statement may touch several, so each is logged on
        // its own; the WHERE is re-used verbatim rather than guessed at.
        $before = self::fetchAll('SELECT * FROM `' . $table . '` WHERE ' . $where, $params);
        $n = self::execute($sql, array_merge(array_values($data), $params));

        foreach ($before as $was) {
            ChangeLog::record($table, 'update', $was, array_merge($was, $data));
        }
        return $n;
    }


    /**
     * Delete rows, recording what they held — and what the database will
     * silently take with them.
     *
     * Every child of a member is ON DELETE CASCADE, so deleting a member
     * removes their contacts, groups, interests, skills and payments without
     * any statement naming those tables.  ChangeLog::cascades() declares
     * those relationships so the children can be read and logged while they
     * still exist.  Use this rather than execute('DELETE ...') for anything
     * worth remembering.
     */
    public static function delete(string $table, string $where, array $params = []): int
    {
        if (!ChangeLog::watching($table)) {
            return self::execute('DELETE FROM `' . $table . '` WHERE ' . $where, $params);
        }

        $spec   = ChangeLog::watched()[$table];
        $doomed = self::fetchAll('SELECT * FROM `' . $table . '` WHERE ' . $where, $params);

        // Read the children while they still exist, but write nothing yet:
        // recording a deletion before it has happened would leave a false
        // entry behind if the statement then failed.
        $children = [];
        foreach ($doomed as $row) {
            if (!isset($row[$spec['key']])) {
                continue;
            }
            foreach (ChangeLog::cascades()[$table] ?? [] as $childTable => $childColumn) {
                foreach (self::fetchAll(
                    'SELECT * FROM `' . $childTable . '` WHERE `' . $childColumn . '` = ?',
                    [$row[$spec['key']]]
                ) as $child) {
                    $children[] = [$childTable, $child];
                }
            }
        }

        $n = self::execute('DELETE FROM `' . $table . '` WHERE ' . $where, $params);

        // Children first, so the history reads in the order things vanished.
        foreach ($children as [$childTable, $child]) {
            ChangeLog::record($childTable, 'delete', $child, null);
        }
        foreach ($doomed as $row) {
            ChangeLog::record($table, 'delete', $row, null);
        }
        return $n;
    }


    /**
     * A freshly inserted row read back, or the submitted values if it cannot
     * be read — a link table with a composite key has no last-insert id.
     */
    private static function rowOrData(string $table, int $id, array $data): array
    {
        $spec = ChangeLog::watched()[$table] ?? null;

        // A link table has no auto-increment id to look up, and its caller
        // supplies the whole key, so the submitted values already *are* the
        // row.  Looking one up by a key the caller provided would, on those
        // tables, fetch somebody else's row entirely.
        if ($spec === null || $id <= 0 || array_key_exists($spec['key'], $data)) {
            return $data;
        }

        return self::fetchOne(
            'SELECT * FROM `' . $table . '` WHERE `' . $spec['key'] . '` = ?', [$id]
        ) ?? $data;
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
