<?php

namespace ThreeDevs\QuickPdo;

use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use ThreeDevs\CallReturn\CallReturn;
use Throwable;

class QuickPdo
{
    private $dbUser = false;
    private $dbPassword = false;
    private $dbName = false;
    private $dbHost = false;
    private $dbPort = '3306';
    private $characterEncoding = 'utf8mb4';

    private ?PDO $connection = null;

    const QUERY_RETURN_INSERT_ID = 1;
    const QUERY_RETURN_ROW_COUNT = 2;
    const QUERY_RETURN_DATA = 3;
    const QUERY_RETURN_STATEMENT = 4;

    /**
     * QuickPdo constructor.
     * @param string $dbUser
     * @param string $dbPassword
     * @param string $dbName
     * @param string $dbHost
     * @param string $dbPort
     * @param string $characterEncoding
     */
    public function __construct($dbUser, $dbPassword, $dbName, $dbHost = 'localhost', $dbPort = '3306', $characterEncoding = 'utf8mb4')
    {
        $this->dbUser = $dbUser;
        $this->dbPassword = $dbPassword;
        $this->dbName = $dbName;
        $this->dbHost = $dbHost;
        $this->dbPort = $dbPort;
        $this->characterEncoding = $characterEncoding;
    }

    public function connect()
    {
        $dsn = "mysql:host=$this->dbHost;dbname=$this->dbName;charset=$this->characterEncoding;port=$this->dbPort";

        try {
            $this->connection = new PDO($dsn, $this->dbUser, $this->dbPassword, $this->connectionOptions());
        } catch (PDOException $e) {
            //throw new PDOException($e->getMessage(), (int)$e->getCode());
            return false;
        }

        return true;
    }

    /**
     * The PDO options the connection opens with. A subclass adds or changes flags here
     * (array_replace(parent::connectionOptions(), [...])) before anything connects.
     */
    protected function connectionOptions(): array
    {
        return [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
    }

    /**
     * The PDO that every method runs on. A subclass that opens the connection itself
     * (EzSql connects lazily, as ezSQL did) returns its own here.
     */
    protected function connection(): ?PDO
    {
        return $this->connection;
    }

    public function getPDO()
    {
        return $this->connection();
    }

    /**
     * The same as quickQuery(). The return type is not declared so that a subclass can give
     * query() another meaning (EzSql keeps ezSQL's query()); quickQuery() never changes.
     *
     * @return CallReturn
     */
    public function query(string $sql, array $replacers = [], int $query_return = self::QUERY_RETURN_STATEMENT)
    {
        return $this->quickQuery($sql, $replacers, $query_return);
    }

    /** @return QueryResult */
    public function quickQuery(string $sql, array $replacers = [], int $query_return = self::QUERY_RETURN_STATEMENT): CallReturn
    {
        $ret = new QueryResult();

        try {
            $statement = $this->run_bound($sql, $replacers);

            $return_value = null;

            switch ($query_return){
                case self::QUERY_RETURN_INSERT_ID:
                    $return_value = $this->connection()->lastInsertId();
                    break;
                case self::QUERY_RETURN_ROW_COUNT:
                    $return_value = $statement->rowCount();
                    break;
                case self::QUERY_RETURN_DATA:
                    $return_value = $statement->fetchAll();
                    break;
                case self::QUERY_RETURN_STATEMENT:
                    $return_value = $statement;
                    break;
            }

            $ret->add_success($return_value);
        }
        catch (PDOException $e){
            $ret->add_exception($e);
        }

        return $ret;
    }

    /**
     * Runs $work($this) in a transaction and returns what it returns. The transaction is rolled back when
     * $work throws, or returns a CallReturn error. A failed query does not throw by itself: use orThrow()
     * on each one, or the work goes on and is committed.
     *
     * Inside an open transaction on this connection $work joins it, and its owner commits or rolls back.
     * $work runs up to $attempts times when a deadlock is thrown, so it must be safe to repeat.
     *
     * @return mixed
     */
    public function transaction(callable $work, int $attempts = 3)
    {
        $pdo = $this->connection();
        if ($pdo->inTransaction()) return $work($this);

        for ($attempt = 1; ; $attempt++) {
            $pdo->beginTransaction();
            try {
                $result = $work($this);
                if ($result instanceof CallReturn && $result->is_error()) $pdo->rollBack();
                else $pdo->commit();
                return $result;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $deadlock = $e instanceof PDOException && QueryException::from($e)->getSqlState() === '40001';
                if (!$deadlock || $attempt >= $attempts) throw $e;
            }
        }
    }

    /** Private, so a subclass's own select() (EzSql has ezSQL's) never replaces it here. */
    private function select(string $fetch_mode, string $sql, array $replacers = [], string $class = '', bool $single = false)
    {
        $ret = $this->quickQuery($sql, $replacers);

        if($ret->is_success()){
            switch ($fetch_mode){
                case "assoc":
                    $data = $single ? $ret->get_data()->fetch(PDO::FETCH_ASSOC) : $ret->get_data()->fetchAll(PDO::FETCH_ASSOC);
                    break;
                case "num":
                    $data = $single ? $ret->get_data()->fetch(PDO::FETCH_NUM) : $ret->get_data()->fetchAll(PDO::FETCH_NUM);
                    break;
                case "object":
                    $data = $single ? $ret->get_data()->fetch(PDO::FETCH_OBJ) : $ret->get_data()->fetchAll(PDO::FETCH_OBJ);
                    break;
                case "column":
                    $data = $single ? $ret->get_data()->fetch(PDO::FETCH_COLUMN) : $ret->get_data()->fetchAll(PDO::FETCH_COLUMN);
                    break;
                case "key_pair":
                    $data = $single ? $ret->get_data()->fetch(PDO::FETCH_KEY_PAIR) : $ret->get_data()->fetchAll(PDO::FETCH_KEY_PAIR);
                    break;
                case "unique_indexed":
                    $data = $ret->get_data()->fetchAll(PDO::FETCH_UNIQUE);
                    break;
                case "group_indexed":
                    $data = $ret->get_data()->fetchAll(PDO::FETCH_GROUP);
                    break;
                case "group_indexed_column":
                    $data = $ret->get_data()->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_COLUMN);
                    break;
                case "class":
                    $data = $single ? $ret->get_data()->fetchObject($class) : $ret->get_data()->fetchAll(PDO::FETCH_CLASS, $class);
                    break;
                default:
                    $data = [];
                    break;
            }

            $ret->clear_data();
            $ret->add_data($data);
        }

        return $ret;
    }

    /** @return QueryResult */
    public function selectAssoc(string $sql, array $replacers = [], bool $single = false)
    {
        return $this->select('assoc', $sql, $replacers, '', $single);
    }

    /** @return QueryResult */
    public function selectNum(string $sql, array $replacers = [], bool $single = false)
    {
        return $this->select('num', $sql, $replacers, '', $single);
    }

    /** @return QueryResult */
    public function selectObject(string $sql, array $replacers = [], bool $single = false)
    {
        return $this->select('object', $sql, $replacers, '', $single);
    }

    /** @return QueryResult */
    public function selectColumn(string $sql, array $replacers = [], bool $single = false)
    {
        return $this->select('column', $sql, $replacers, '', $single);
    }

    /** @return QueryResult */
    public function selectKeyPair(string $sql, array $replacers = [], bool $single = false)
    {
        return $this->select('key_pair', $sql, $replacers, '', $single);
    }

    /** @return QueryResult */
    public function selectUniqueIndexed(string $sql, array $replacers = [])
    {
        return $this->select('unique_indexed', $sql, $replacers);
    }

    /** @return QueryResult */
    public function selectGroupIndexed(string $sql, array $replacers = [])
    {
        return $this->select('group_indexed', $sql, $replacers);
    }

    /** @return QueryResult */
    public function selectGroupIndexedColumn(string $sql, array $replacers = [])
    {
        return $this->select('group_indexed_column', $sql, $replacers);
    }

    /** @return QueryResult */
    public function selectClass(string $sql, string $class, array $replacers = [], bool $single = false)
    {
        return $this->select('class', $sql, $replacers, $class, $single);
    }

    /** @return QueryResult */
    public function insert(string $table, array $data)
    {
        $ret = new QueryResult();

        $cols = array_keys($data);
        self::check_columns($cols);

        try {
            $this->run_bound('INSERT INTO '.$table.' (`'.implode('`,`', $cols).'`) VALUES (:'.implode(',:', $cols).')', $data);

            $ret->add_success($this->connection()->lastInsertId());

        } catch (PDOException $e){
            $ret->add_exception($e);
        }

        return $ret;
    }

    /** @return QueryResult */
    public function insert_multiple(string $table, array $rows)
    {
        $ret = new QueryResult();

        if (empty($rows)) {
            $ret->add_error('No data provided');
            return $ret;
        }

        // Ensure numeric array of rows
        if (!$this->is_list_array($rows)) {
            $ret->add_error('Data must be a numeric array of associative arrays');
            return $ret;
        }

        // First row determines columns
        $columns = array_keys($rows[0]);
        self::check_columns($columns);

        // Validate all rows have same columns
        foreach ($rows as $index => $row) {
            if (array_keys($row) !== $columns) {
                $ret->add_error("Column mismatch at row index {$index}");
                return $ret;
            }
        }

        try {

            $placeholders = [];
            $bindings = [];

            foreach ($rows as $rowIndex => $row) {

                $rowPlaceholders = [];

                foreach ($row as $column => $value) {

                    $placeholder = $column . '_' . $rowIndex;

                    $rowPlaceholders[] = ':' . $placeholder;

                    $bindings[$placeholder] = $value;
                }

                $placeholders[] = '(' . implode(',', $rowPlaceholders) . ')';
            }

            $sql = '
            INSERT INTO ' . $table . '
            (`' . implode('`,`', $columns) . '`)
            VALUES ' . implode(',', $placeholders);

            $statement = $this->run_bound($sql, $bindings);

            $ret->add_success([
                'inserted_rows' => $statement->rowCount(),
                'first_insert_id' => $this->connection()->lastInsertId()
            ]);

        } catch (PDOException $e) {
            $ret->add_exception($e);
        }

        return $ret;
    }

    /** @return QueryResult */
    public function update(string $table, array $data, string $condition_part = '', array $condition_values = [])
    {
        $ret = new QueryResult();

        self::check_columns(array_keys($data));
        $replacers = self::array_combine_duplicate_keys($data, $condition_values);

        $sql = 'UPDATE '.$table.' SET';

        $updates = [];

        foreach($data as $col => $val){
            $updates[] = " `$col` = :$col";
        }

        $sql .= implode(', ', $updates);

        if(strlen($condition_part)){
            $sql .= " WHERE ".$condition_part;
        }

        try {
            $ret->add_success($this->run_bound($sql, $replacers)->rowCount());

        } catch (PDOException $e){
            $ret->add_exception($e);
        }

        return $ret;
    }

    /** @return QueryResult */
    public function delete(string $table, string $condition_part = '', array $condition_values = [])
    {
        $ret = new QueryResult();

        $sql = 'DELETE FROM '.$table;

        if(strlen($condition_part)) $sql .= " WHERE ".$condition_part;

        try {
            $ret->add_success($this->run_bound($sql, $condition_values)->rowCount());

        } catch (PDOException $e){
            $ret->add_exception($e);
        }

        return $ret;
    }

    /** All rows as objects; [] when there are none. A failed query throws its QueryException. */
    public function fetchObjects(string $sql, array $replacers = []): array
    {
        return $this->selectObject($sql, $replacers)->orThrow()->get_data();
    }

    /**
     * All rows as objects, keyed by $column; a later row with the same value replaces an earlier one.
     * A failed query throws, and so does a column that the rows do not have.
     */
    public function fetchObjectsBy(string $sql, string $column, array $replacers = []): array
    {
        $rows = [];
        foreach ($this->fetchObjects($sql, $replacers) as $row) {
            if (!property_exists($row, $column)) throw new InvalidArgumentException("The rows have no column $column.");
            $rows[(string)$row->$column] = $row;
        }
        return $rows;
    }

    /** The first row as an object, or null when there is none. A failed query throws. */
    public function fetchObject(string $sql, array $replacers = []): ?object
    {
        return $this->selectObject($sql, $replacers, true)->orThrow()->get_data() ?: null;
    }

    /**
     * The first column of the first row, or null when there is no row.
     *
     * @return mixed
     */
    public function fetchValue(string $sql, array $replacers = [])
    {
        $row = $this->selectNum($sql, $replacers, true)->orThrow()->get_data();
        return $row ? $row[0] : null;
    }

    /** The first column of every row, as a list. A failed query throws. */
    public function fetchColumn(string $sql, array $replacers = []): array
    {
        return $this->selectColumn($sql, $replacers)->orThrow()->get_data();
    }

    /** The first column as keys, the second as values. A failed query throws. */
    public function fetchPairs(string $sql, array $replacers = []): array
    {
        return $this->selectKeyPair($sql, $replacers)->orThrow()->get_data();
    }

    /** Runs a write and returns the number of changed rows. A failed query throws. */
    public function execute(string $sql, array $replacers = []): int
    {
        return $this->quickQuery($sql, $replacers, self::QUERY_RETURN_ROW_COUNT)->orThrow()->get_data();
    }

    /** Called with the SQL of every query of this class before it runs, for example to count or keep them. */
    protected function before_query(string $sql): void
    {
    }

    /** Values that the SQL needs besides $replacers. EzSql adds the ones registered with param(). */
    protected function replacers(string $sql, array $replacers): array
    {
        return $replacers;
    }

    private function run_bound(string $sql, array $replacers): PDOStatement
    {
        $replacers = $this->replacers($sql, $replacers);
        foreach ($replacers as $col => $val) {
            // PDO would save the word "Array".
            if (is_array($val)) throw new InvalidArgumentException("The value for :$col is an array; it must be a string, number, bool or null.");
        }

        $this->before_query($sql);
        $statement = $this->connection()->prepare($sql);
        foreach ($replacers as $col => $val) $statement->bindValue(':'.$col, $val);
        $statement->execute();

        return $statement;
    }

    /** Column names are written into the SQL, so only plain names pass: array keys may come from a request. */
    private static function check_columns(array $columns): void
    {
        foreach ($columns as $column) {
            if (!preg_match('/^\w+$/D', (string)$column)) throw new InvalidArgumentException('Not a column name: '.$column);
        }
    }

    public static function array_combine_duplicate_keys(array $a, array $b)
    {
        $output = $a;
        foreach ($b as $i=>$v){
            if(array_key_exists($i, $output)){
                $limit = 0;
                $new_key = $i;
                while (++$limit <= 1000){
                    $new_key = $i.$limit;
                    if(!array_key_exists($new_key, $output)){
                        $limit = 0;
                        break;
                    }
                }
                if($limit == 0) $output[$new_key] = $v;
                else{
                    trigger_error('array_combine_duplicate_keys can not create an unique key, sorry, limit reached', E_USER_ERROR);
                }
            }
            else $output[$i] = $v;
        }

        return $output;
    }

    public function closeConnection()
    {
        $this->connection = null;
    }

    private function is_list_array(array $array): bool
    {
        // PHP 8.1+
        if (function_exists('array_is_list')) {
            return array_is_list($array);
        }

        // Fallback for older PHP versions
        return array_keys($array) === range(0, count($array) - 1);
    }
}