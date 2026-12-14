<?php

namespace ThreeDevs\QuickPdo;

use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use ReflectionProperty;
use stdClass;
use Throwable;

/**
 * A drop-in replacement for ezSQL_mysqli (ezSQL 2.17) that runs on PDO.
 *
 * It keeps ezSQL's public methods, properties, return values and quirks, so
 * code written for ezSQL works unchanged:
 * - every value is fetched as a string (NULL stays null), as mysqli returns it;
 * - SQL is sent exactly as given (emulated prepares, no placeholder parsing);
 * - escape() gives the same bytes as mysqli::real_escape_string();
 * - new code can bind values instead of escaping them: the getters,
 *   query_insert_replace() and query_update_delete() take an optional trailing
 *   $params, e.g. get_row($sql, params: ['id' => $id]); placeholders are parsed
 *   only when $params is given;
 * - SQL built as a string can bind its values with EzSql::param($value) in place
 *   of a quoted escape(): "WHERE id = ".EzSql::param($id);
 * - SQL errors throw \mysqli_sql_exception with the server's code and message
 *   when mysqli reports errors strictly (the PHP 8.1+ default), and return
 *   false and fill last_error / captured_errors otherwise.
 *
 * It is a QuickPdo: selectAssoc(), selectKeyPair(), insert(), update(), delete(),
 * insert_multiple(), quickQuery() and getPDO() run on the same connection, so inside
 * the same transactions. They keep QuickPdo's behaviour (a CallReturn; an SQL error
 * is a CallReturn error, not an exception), with this connection's flags: values come
 * back as strings. query() is ezSQL's; QuickPdo's query() is quickQuery() here.
 *
 * Method signatures are untyped on purpose: subclasses written for ezSQL
 * override them without types. A subclass that overrides query() must accept its
 * three parameters, query($query, $params = [], $query_return = null), because
 * QuickPdo declares them.
 */
class EzSql extends QuickPdo
{
    const OBJECT = 'OBJECT';
    const ARRAY_A = 'ARRAY_A';
    const ARRAY_N = 'ARRAY_N';

    const ERRORS = [
        1 => 'Require $dbuser and $dbpassword to connect to a database server',
        2 => 'Error establishing a database connection. Correct user/password? Correct hostname? Database server running?',
        3 => 'Require $dbname to select a database',
        4 => 'Database connection is not active',
        5 => 'Unexpected error while trying to select database',
    ];

    /** Row shape returned by get_row() and get_results() when no $output is passed. */
    public $default_return = self::ARRAY_A;

    /**
     * true: SQL errors throw. false: they return false and are recorded.
     * null: follow mysqli's report mode (throw when MYSQLI_REPORT_STRICT is set), as ezSQL did.
     */
    public $throw_errors = null;

    /** Keep every query and its call stack in $all_queries. */
    public $record_queries = false;

    public $trace = false;
    public $debug_all = false;
    public $debug_called = false;
    public $vardump_called = false;
    public $show_errors = false;
    public $num_queries = 0;
    public $conn_queries = 0;
    public $last_query = null;
    public $last_error = null;
    public $col_info = null;
    public $captured_errors = [];
    public $timers = [];
    public $total_query_time = 0;
    public $db_connect_time = 0;
    public $trace_log = [];
    public $use_trace_log = false;
    public $do_profile = false;
    public $profile_times = [];
    public $last_result = [];
    public $insert_id = null;
    public $debug_echo_is_on = true;

    /** Values registered by param(), by placeholder name, for every EzSql in the process. */
    private static array $registered = [];
    private static int $registered_seq = 0;
    /** Random per process, so text that someone typed never matches a placeholder. */
    private static string $registered_prefix = '';
    /** param() keeps at most this many values; past it, the half least recently created or used is dropped. */
    const REGISTERED_LIMIT = 100000;

    /** ezSQL's disk cache settings. Kept so code that sets them still works; there is no disk cache. */
    public $cache_dir = false;
    public $cache_queries = false;
    public $cache_inserts = false;
    public $use_disk_cache = false;
    public $cache_timeout = 24;
    public $sql_log_file = false;
    public $from_disk_cache = null;

    public $dbuser = false;
    public $dbpassword = false;
    public $dbname = false;
    public $dbhost = false;
    public $dbport = false;
    public $encoding = false;
    public $rows_affected = false;
    public $all_queries = [];
    /** @var PDO|null */
    public $dbh = null;
    public $func_call = null;
    public $result = null;
    public $num_rows = null;
    /** @deprecated ezSQL reconnected after this many queries. Connections are never recycled here. */
    public $max_queries_before_reconnect = 0;

    public function __construct($dbuser = '', $dbpassword = '', $dbname = '', $dbhost = 'localhost', $encoding = 'utf8')
    {
        $this->dbuser = $dbuser;
        $this->dbpassword = $dbpassword;
        $this->dbname = $dbname;
        list($this->dbhost, $this->dbport) = $this->get_host_port($dbhost, 3306);
        $this->encoding = $encoding;
        parent::__construct($dbuser, $dbpassword, $dbname, $this->dbhost, $this->dbport, self::charset($encoding) ?: 'utf8mb4');
    }

    /** Split "host:port". Returns [host, port], using $default when no port is given. */
    public function get_host_port($host, $default = false)
    {
        $port = $default;
        if (false !== strpos((string)$host, ':')) {
            list($host, $port) = explode(':', $host);
            $port = (int)$port;
        }
        return [$host, $port];
    }

    public function quick_connect($dbuser = '', $dbpassword = '', $dbname = '', $dbhost = 'localhost', $dbport = '3306', $encoding = '')
    {
        if (!$this->connect($dbuser, $dbpassword, $dbhost, $dbport)) return false;
        if (!$this->select($dbname, $encoding)) return false;
        return true;
    }

    /** Like ezSQL, the port comes from the constructor's "host:port"; the $dbport argument is ignored when that is set. */
    public function connect($dbuser = '', $dbpassword = '', $dbhost = 'localhost', $dbport = false)
    {
        $dbport = $this->dbport;
        $this->timer_start('db_connect_time');

        if (!$dbport) {
            list($dbhost, $dbport) = $this->get_host_port($dbhost, 3306);
        }

        if (!$dbuser) {
            $error = self::ERRORS[1];
            $this->register_error($error);
            $this->log_query_error($error, 'CONNECT');
            $this->show_errors ? trigger_error($error, E_USER_WARNING) : null;
            return false;
        }

        try {
            $this->dbh = $this->open($dbhost, $dbport, $dbuser, $dbpassword);
        } catch (PDOException $e) {
            if ($this->throws()) throw $this->convert($e);
            $error = self::parts($e)[2] ?: self::ERRORS[2];
            $this->register_error($error);
            $this->log_query_error($error, 'CONNECT');
            $this->show_errors ? trigger_error($error, E_USER_WARNING) : null;
            return false;
        }

        $this->dbuser = $dbuser;
        $this->dbpassword = $dbpassword;
        $this->dbhost = $dbhost;
        $this->dbport = $dbport;
        $this->conn_queries = 0;
        return true;
    }

    /** QuickPdo's options, with the flags that make PDO behave like mysqli under ezSQL. */
    protected function connectionOptions(): array
    {
        return array_replace(parent::connectionOptions(), [
            // Emulated prepares send SQL as text, like mysqli::query(); real prepares
            // use the binary protocol, which formats FLOAT columns differently.
            PDO::ATTR_EMULATE_PREPARES => true,
            // mysqli returns every value as a string; PDO would return ints and floats.
            PDO::ATTR_STRINGIFY_FETCHES => true,
            // mysqli::query() runs one statement only.
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        ]);
    }

    /** The connection QuickPdo's methods run on: this one, opened on first use as ezSQL did. */
    protected function connection(): ?PDO
    {
        if (!$this->dbh) {
            $this->connect($this->dbuser, $this->dbpassword, $this->dbhost, $this->dbport);
            $this->select($this->dbname, $this->encoding);
        }
        return $this->dbh;
    }

    /** QuickPdo's name for disconnect(). */
    public function closeConnection()
    {
        $this->disconnect();
    }

    /** Opens the PDO connection. The charset is set here so PDO::quote() escapes for it, as mysqli::set_charset() did. */
    protected function open($host, $port, $user, $password)
    {
        $options = $this->connectionOptions();
        $dsn = 'mysql:host='.$host.';port='.(int)$port;
        $charset = self::charset($this->encoding);
        if ($charset !== '') {
            try {
                return @new PDO($dsn.';charset='.$charset, $user, $password, $options);
            } catch (PDOException $e) {
                // ezSQL skipped a charset the server does not know.
                if (self::parts($e)[1] !== 2019) throw $e;
            }
        }
        return @new PDO($dsn, $user, $password, $options);
    }

    public function select($dbname = '', $encoding = '')
    {
        if (!$dbname) {
            $error = self::ERRORS[3];
            $this->register_error($error);
            $this->log_query_error($error, 'SELECT_DATABASE');
            $this->show_errors ? trigger_error($error, E_USER_WARNING) : null;
            return false;
        }
        if (!$this->dbh) {
            $error = self::ERRORS[4];
            $this->register_error($error);
            $this->log_query_error($error, 'SELECT_DATABASE');
            $this->show_errors ? trigger_error($error, E_USER_WARNING) : null;
            return false;
        }

        try {
            @$this->dbh->exec('USE `'.str_replace('`', '``', (string)$dbname).'`');
        } catch (PDOException $e) {
            if ($this->throws()) throw $this->convert($e);
            $error = self::parts($e)[2] ?: self::ERRORS[5];
            $this->register_error($error);
            $this->log_query_error($error, 'SELECT_DATABASE');
            $this->show_errors ? trigger_error($error, E_USER_WARNING) : null;
            return false;
        }

        $this->dbname = $dbname;
        $charset = self::charset($encoding);
        if ($charset !== '') {
            // mysqli::set_charset() runs SET NAMES, which gives the server's default
            // collation for the charset; the connection handshake alone may not.
            try {
                @$this->dbh->exec('SET NAMES '.$this->dbh->quote($charset));
            } catch (PDOException $e) {
                // ezSQL ignored a charset the server does not list.
            }
        }
        return true;
    }

    /** Escape a value for use inside a quoted SQL string. Connects if needed. */
    public function escape($str)
    {
        if (!$this->dbh) {
            $this->connect($this->dbuser, $this->dbpassword, $this->dbhost, $this->dbport);
            $this->select($this->dbname, $this->encoding);
        }
        return substr($this->dbh->quote((string)$str), 1, -1);
    }

    public function deep_escape($value)
    {
        if (is_array($value)) {
            foreach ($value as $i => $v) {
                if (is_array($v)) $value[$i] = $this->deep_escape($v);
                else $value[$i] = $this->escape($v);
            }
        } else $value = $this->escape($value);

        return $value;
    }

    public function sysdate()
    {
        return 'NOW()';
    }

    /**
     * Run a query. Returns the number of rows for a SELECT/SHOW, the number of
     * changed rows for anything else, or false on an error that does not throw.
     * With $params the values are bound, as in the getters.
     *
     * Given a QuickPdo::QUERY_RETURN_* mode it is QuickPdo's query() instead and
     * returns a CallReturn (the same as quickQuery()).
     */
    public function query($query, $params = [], $query_return = null)
    {
        // ezSQL's query() took one argument; anything but an array in second place is still ignored.
        $params = is_array($params) ? $params : [];
        if ($query_return !== null) return $this->quickQuery((string)$query, $params, (int)$query_return);
        return $this->run($query, false, $params);
    }

    /** Run a SELECT and keep its first column as keys and its second (or first) as values in $last_result. */
    public function query_pluck($query)
    {
        return $this->run($query, true);
    }

    /**
     * With $params the query runs as a prepared statement, without going through
     * query(). Without them nothing changes: callers use query(), so subclasses that
     * override it still see every query, and the recorded call stack stays the same.
     */
    private function run($query, bool $pluck, array $params = [])
    {
        $this->flush();
        $query = trim((string)$query);
        $this->func_call = "\$db->query(\"$query\")";
        $this->last_query = $query;
        $params = self::with_registered($query, $params);

        if ($this->should_record_queries()) {
            $source = [];
            foreach (debug_backtrace() as $frame) {
                $source[] = ['line' => $frame['line'] ?? null, 'file' => $frame['file'] ?? null];
            }
            $this->all_queries[] = ['query' => $query, 'source' => $source];
        }

        $this->count(true, true);
        $timer = $this->num_queries;
        $this->timer_start($timer);

        if (!$this->dbh) {
            $this->connect($this->dbuser, $this->dbpassword, $this->dbhost, $this->dbport);
            $this->select($this->dbname, $this->encoding);
            if (!$this->dbh) return false;
        }

        try {
            if ($params) {
                // Emulated prepares: PDO writes the values into the SQL (strings quoted as
                // escape() would) and sends it as one text query, the same way query() does.
                $statement = $this->dbh->prepare($query);
                self::bind($statement, $params);
                @$statement->execute();
            } else {
                // An empty query throws ValueError, as mysqli::query('') does.
                $statement = @$this->dbh->query($query);
            }
        } catch (PDOException $e) {
            if ($this->throws()) throw $this->convert($e);
            $error = self::parts($e)[2];
            $this->register_error($error);
            // ezSQL's query_pluck() did not log its errors.
            if (!$pluck) $this->log_query_error($error, $query);
            $this->show_errors ? trigger_error($error, E_USER_WARNING) : null;
            return false;
        }

        $columns = $statement->columnCount();
        if ($columns === 0) {
            $this->rows_affected = $statement->rowCount();
            if (preg_match('/^(insert|replace)\s+/i', $query)) {
                $this->insert_id = (int)$this->dbh->lastInsertId();
            }
            $return_val = $this->rows_affected;
        } else {
            $this->col_info = self::column_info($statement, $columns);
            if ($pluck) {
                $value = $columns > 1 ? 1 : 0;
                $num_rows = 0;
                while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                    $this->last_result[$row[0]] = $row[$value];
                    $num_rows++;
                }
            } else {
                $rows = $statement->fetchAll(PDO::FETCH_OBJ);
                // ezSQL leaves $last_result null when there are no rows.
                if ($rows) $this->last_result = $rows;
                $num_rows = count($rows);
            }
            $this->num_rows = $num_rows;
            $return_val = $num_rows;
        }
        $statement->closeCursor();

        $this->trace || $this->debug_all ? $this->debug() : null;
        $this->timer_update_global($timer);
        if ($this->use_trace_log) {
            $this->trace_log[] = $this->debug(false);
        }

        return $return_val;
    }

    /**
     * Binds by name (['id' => 1] or [':id' => 1]) or, for a list, by position (? placeholders).
     * An int is sent unquoted (so LIMIT ? works), a bool as 1 or 0, null as NULL, anything else as a quoted string.
     */
    private static function bind(PDOStatement $statement, array $params): void
    {
        $positional = array_keys($params) === range(0, count($params) - 1);
        foreach ($params as $key => $value) {
            if (is_bool($value)) $value = (int)$value;
            if (is_object($value) && method_exists($value, '__toString')) $value = (string)$value;
            if ($value !== null && !is_scalar($value)) {
                throw new InvalidArgumentException("Parameter {$key} must be a string, number, bool or null, not ".get_debug_type($value).'.');
            }
            $type = $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            $statement->bindValue($positional ? $key + 1 : ':'.ltrim((string)$key, ':'), $value, $type);
        }
    }

    /**
     * A bound value for SQL that is built as a string. Returns a placeholder (":ezp12") to write
     * where the code had a quoted, escaped value, without the quotes:
     *
     *     "WHERE name = '".$db->escape($name)."'"   becomes   "WHERE name = ".EzSql::param($name)
     *
     * The value is kept until a query containing the placeholder runs, on any EzSql; it is then
     * bound and sent as a quoted string, so MySQL receives exactly what the escaped literal sent.
     * The value is used as PHP turns it into a string: null and false give '', true gives '1'.
     * The SQL keeps working when it is built in one place and run in another (helpers, sub-queries,
     * a count query that reuses a condition), as long as it runs in the same PHP process.
     */
    public static function param($value): string
    {
        if (is_array($value)) {
            // What "'".$array."'" gave.
            trigger_error('Array to string conversion', E_USER_WARNING);
            $value = 'Array';
        }
        if (self::$registered_prefix === '') self::$registered_prefix = 'ezp'.bin2hex(random_bytes(4)).'_';
        $name = self::$registered_prefix.(++self::$registered_seq);
        self::$registered[$name] = (string)$value;
        if (count(self::$registered) > self::REGISTERED_LIMIT) {
            self::$registered = array_slice(self::$registered, -intdiv(self::REGISTERED_LIMIT, 2), null, true);
        }
        return ':'.$name;
    }

    /**
     * Placeholders for an IN (...) list, joined with commas: "IN ('".implode("','", $values)."')"
     * becomes "IN (".EzSql::param_list($values).")". An empty list gives one '' value, as before.
     */
    public static function param_list(iterable $values): string
    {
        $placeholders = [];
        foreach ($values as $value) $placeholders[] = self::param($value);
        return $placeholders ? implode(',', $placeholders) : self::param('');
    }

    /**
     * The SQL with its param() values written in as quoted literals, to show or check SQL (debug
     * output, tests). Run the SQL itself, not this: the server should receive the bound values.
     */
    public static function interpolate(string $sql): string
    {
        $prefix = ':'.self::$registered_prefix;
        if (!self::$registered || strpos($sql, $prefix) === false) return $sql;
        return preg_replace_callback('/(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|`[^`]*`|--[^\n]*|\/\*.*?\*\/)|'.preg_quote($prefix, '/').'(\d+)\b/s', function ($m) {
            if (($m[2] ?? '') === '') return $m[0];
            $value = self::$registered[self::$registered_prefix.$m[2]] ?? null;
            if ($value === null) return $m[0];
            return "'".strtr($value, ['\\' => '\\\\', "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "'" => "\\'", '"' => '\\"', "\x1a" => '\\Z'])."'";
        }, $sql);
    }

    /** $params plus the param() values the query uses. */
    private static function with_registered(string $query, array $params): array
    {
        $prefix = ':'.self::$registered_prefix;
        if (!self::$registered || strpos($query, $prefix) === false) return $params;
        // Quoted text and comments are matched first and left alone (stored SQL text, say). A quoted
        // value that is just a placeholder is the mistake '".EzSql::param($x)."': it would save the name.
        preg_match_all('/(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|`[^`]*`|--[^\n]*|\/\*.*?\*\/)|'.preg_quote($prefix, '/').'(\d+)\b/s', $query, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if (($match[2] ?? '') === '') {
                if (preg_match('/^[\'"]\s*'.preg_quote($prefix, '/').'\d+\s*[\'"]$/', $match[1])) {
                    throw new \LogicException('A placeholder from EzSql::param() is inside quotes: write it without quotes.');
                }
                continue;
            }
            $name = self::$registered_prefix.$match[2];
            if (!array_key_exists($name, self::$registered)) {
                throw new \LogicException("The value for :{$name} is no longer kept: run SQL built with EzSql::param() soon after building it.");
            }
            $params[$name] = self::$registered[$name];
            // most recently used last, so values that SQL keeps reusing (a long job's conditions) stay
            unset(self::$registered[$name]);
            self::$registered[$name] = $params[$name];
        }
        return $params;
    }

    private static function params_without_query(): InvalidArgumentException
    {
        return new InvalidArgumentException('$params needs the $query it belongs to; without a query the getter reads the last result.');
    }

    private static function column_info(PDOStatement $statement, int $columns): array
    {
        $info = [];
        for ($i = 0; $i < $columns; $i++) {
            $meta = $statement->getColumnMeta($i) ?: [];
            $info[$i] = (object)[
                'name' => $meta['name'] ?? '',
                'table' => $meta['table'] ?? '',
                'type' => $meta['native_type'] ?? '',
                'max_length' => $meta['len'] ?? 0,
                'flags' => $meta['flags'] ?? [],
            ];
        }
        return $info;
    }

    public function query_insert_replace(string $sql, array $params = [])
    {
        $query = $params ? $this->run($sql, false, $params) : $this->query($sql);

        $ret = ['error' => [], 'success' => 0];
        if ($query) $ret['success'] = $this->insert_id;
        else {
            foreach ($this->captured_errors as $e) {
                $ret['error'][] = $e['error_str'];
            }
        }
        return $ret;
    }

    public function query_update_delete(string $sql, array $params = [])
    {
        $query = $params ? $this->run($sql, false, $params) : $this->query($sql);

        $ret = ['error' => [], 'success' => 0];
        if ($query) $ret['success'] = $this->rows_affected;
        else {
            foreach ($this->captured_errors as $e) {
                $ret['error'][] = $e['error_str'];
            }
        }
        return $ret;
    }

    public function disconnect()
    {
        $this->conn_queries = 0;
        $this->dbh = null;
    }

    public function register_error($err_str)
    {
        $this->last_error = $err_str;
        $this->captured_errors[] = ['error_str' => $err_str, 'query' => $this->last_query];
    }

    public function show_errors()
    {
        $this->show_errors = true;
    }

    public function hide_errors()
    {
        $this->show_errors = false;
    }

    public function flush()
    {
        $this->last_result = null;
        $this->col_info = null;
        $this->last_query = null;
        $this->from_disk_cache = false;
    }

    /** One value. Without a query it reads the last result. An empty string comes back as null. */
    public function get_var($query = null, $x = 0, $y = 0, array $params = [])
    {
        $this->func_call = "\$db->get_var(\"$query\",$x,$y)";

        if ($query) {
            $params ? $this->run($query, false, $params) : $this->query($query);
        } elseif ($params) {
            throw self::params_without_query();
        }

        if (isset($this->last_result[$y]) && $this->last_result[$y]) {
            $values = array_values(get_object_vars($this->last_result[$y]));
        }

        return (isset($values[$x]) && $values[$x] !== '') ? $values[$x] : null;
    }

    public function get_row($query = null, $output = null, $y = 0, array $params = [])
    {
        $output = $output ?? $this->default_return;
        $this->func_call = "\$db->get_row(\"$query\",$output,$y)";

        if ($query) {
            $params ? $this->run($query, false, $params) : $this->query($query);
        } elseif ($params) {
            throw self::params_without_query();
        }

        if ($output == self::OBJECT) {
            return $this->last_result[$y] ?? (new stdClass());
        } elseif ($output == self::ARRAY_A) {
            return isset($this->last_result[$y]) ? get_object_vars($this->last_result[$y]) : [];
        } elseif ($output == self::ARRAY_N) {
            return isset($this->last_result[$y]) ? array_values(get_object_vars($this->last_result[$y])) : [];
        }

        $this->show_errors ? trigger_error(' $db->get_row(string query, output type, int offset) -- Output type must be one of: OBJECT, ARRAY_A, ARRAY_N', E_USER_WARNING) : null;
        return null;
    }

    /** One column of the last result (or of $query) as a list. */
    public function get_col($query = null, $x = 0, array $params = [])
    {
        $new_array = [];

        if ($query) {
            $params ? $this->run($query, false, $params) : $this->query($query);
        } elseif ($params) {
            throw self::params_without_query();
        }

        $j = is_array($this->last_result) ? count($this->last_result) : 0;
        for ($i = 0; $i < $j; $i++) {
            $new_array[$i] = $this->get_var(null, $x, $i);
        }

        return $new_array;
    }

    /**
     * INSERT (no $condition) or UPDATE ... WHERE $condition, with every value escaped.
     * null becomes NULL, an array is joined with commas. $condition is raw SQL.
     * Returns ['error' => [...], 'success' => insert id | true | 0].
     */
    public function insert_update($table, $data, $condition = '', $skip_nulls = false)
    {
        $mode = $condition ? 'update' : 'insert';

        if ($condition)
            $sql = "UPDATE ".$table." SET ";
        else
            $sql = "INSERT INTO ".$table."(";

        if (!$condition) {
            foreach ($data as $i => $v) {
                if ($skip_nulls && is_null($v)) continue;
                $sql .= "`".$this->escape($i)."`,";
            }
            $sql = rtrim($sql, ",").") VALUES(";
        }

        foreach ($data as $i => $v) {
            if ($skip_nulls && is_null($v)) continue;
            if (is_array($v)) $v = implode(',', $v);

            $v = is_null($v) ? $v : $this->escape($v);
            $i = $this->escape($i);

            if ($condition)
                $sql .= is_null($v) ? "`".$i."`= null, " : "`".$i."`='".$v."', ";
            else
                $sql .= is_null($v) ? "null, " : "'".$v."', ";
        }
        $sql = rtrim($sql, ", ").(!$condition ? ')' : '');
        if ($condition)
            $sql .= " WHERE ".$condition;

        $query = $this->query($sql);

        $ret = ['error' => [], 'success' => 0];
        if ($query) {
            $ret['success'] = $mode == 'insert' ? $this->insert_id : true;
        } else {
            foreach ($this->captured_errors as $e) {
                $ret['error'][] = $e['error_str'];
            }
        }
        return $ret;
    }

    /** All rows. With $index_with, rows are keyed by that column (a later duplicate replaces an earlier one). */
    public function get_results($query = null, $index_with = null, $output = null, array $params = [])
    {
        $output = $output ?? $this->default_return;
        $this->func_call = "\$db->get_results(\"$query\", $output)";

        if ($query) {
            $params ? $this->run($query, false, $params) : $this->query($query);
        } elseif ($params) {
            throw self::params_without_query();
        }

        if ($output == self::OBJECT) {
            return $this->last_result;
        }
        if ($output == self::ARRAY_A || $output == self::ARRAY_N) {
            if (!$this->last_result) return [];
            $new_array = [];
            $i = 0;
            foreach ($this->last_result as $row) {
                $temp = get_object_vars($row);
                $key = $index_with ? $temp[$index_with] : $i;
                $new_array[$key] = $output == self::ARRAY_N ? array_values($temp) : $temp;
                $i++;
            }
            return $new_array;
        }
        return null;
    }

    public function get_pluck($query, array $params = [])
    {
        $params ? $this->run($query, true, $params) : $this->query_pluck($query);
        return $this->last_result;
    }

    public function get_col_info($info_type = 'name', $col_offset = -1)
    {
        if (!$this->col_info) return null;
        if ($col_offset == -1) {
            $new_array = [];
            foreach ($this->col_info as $col) {
                $new_array[] = $col->{$info_type} ?? null;
            }
            return $new_array;
        }
        return $this->col_info[$col_offset]->{$info_type} ?? null;
    }

    /** Builds "a = 'x', b = NOW()" from an array, escaping every value except NOW() and NULL. */
    public function get_set($params)
    {
        if (!is_array($params)) {
            $this->register_error('get_set() parameter invalid. Expected array');
            return null;
        }
        $sql = [];
        foreach ($params as $field => $val) {
            if ($val === 'true' || $val === true) $val = 1;
            if ($val === 'false' || $val === false) $val = 0;

            switch ($val) {
                case 'NOW()':
                case 'NULL':
                    $sql[] = "$field = $val";
                    break;
                default:
                    $sql[] = "$field = '".$this->escape($val)."'";
            }
        }
        return implode(', ', $sql);
    }

    /** Query count: all queries, or (with $all false) those on the current connection. */
    public function count($all = true, $increase = false)
    {
        if ($increase) {
            $this->num_queries++;
            $this->conn_queries++;
        }
        return ($all) ? $this->num_queries : $this->conn_queries;
    }

    public function timer_get_cur()
    {
        return microtime(true);
    }

    public function timer_start($timer_name)
    {
        $this->timers[$timer_name] = $this->timer_get_cur();
    }

    public function timer_elapsed($timer_name)
    {
        return round($this->timer_get_cur() - ($this->timers[$timer_name] ?? $this->timer_get_cur()), 2);
    }

    public function timer_update_global($timer_name)
    {
        $elapsed = $this->timer_elapsed($timer_name);
        if ($this->do_profile) {
            $this->profile_times[] = ['query' => $this->last_query, 'time' => $elapsed];
        }
        $this->total_query_time += $elapsed;
        // One timer per query would grow without end in a long-running worker.
        unset($this->timers[$timer_name]);
    }

    /** Prints (and returns) the last query, its error and its result as HTML. */
    public function debug($print_to_screen = true)
    {
        $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
        $html = '<blockquote>';
        if ($this->last_error) $html .= '<p><b>Last Error --</b> ['.$h($this->last_error).']</p>';
        $html .= '<p><b>Query</b> ['.$this->num_queries.'] -- ['.$h($this->last_query).']</p>';
        if ($this->col_info) {
            $html .= '<table border="1" cellpadding="4" cellspacing="0"><tr><th>(row)</th>';
            foreach ($this->col_info as $col) $html .= '<th>'.$h($col->name).'</th>';
            $html .= '</tr>';
            if ($this->last_result) {
                $i = 0;
                foreach ($this->last_result as $row) {
                    $html .= '<tr><td>'.(++$i).'</td>';
                    foreach ((array)$row as $item) $html .= '<td>'.$h($item).'</td>';
                    $html .= '</tr>';
                }
            } else {
                $html .= '<tr><td colspan="'.(count($this->col_info) + 1).'">No Results</td></tr>';
            }
            $html .= '</table>';
        } else {
            $html .= '<p>No Results</p>';
        }
        $html .= '</blockquote><hr>';

        if ($this->debug_echo_is_on && $print_to_screen) echo $html;
        $this->debug_called = true;
        return $html;
    }

    /** Prints (and returns) a variable together with the last query. */
    public function vardump($mixed = '')
    {
        $html = '<pre>'.htmlspecialchars(print_r($mixed ?: 'No Value / False', true), ENT_QUOTES)
            ."\n\nType: ".ucfirst(gettype($mixed))
            ."\nLast Query [".$this->num_queries.']: '.htmlspecialchars((string)($this->last_query ?: 'NULL'), ENT_QUOTES)
            ."\nLast Function Call: ".htmlspecialchars((string)($this->func_call ?: 'None'), ENT_QUOTES)
            ."\nLast Rows Returned: ".(is_array($this->last_result) ? count($this->last_result) : 0)
            .'</pre><hr>';
        if ($this->debug_echo_is_on) echo $html;
        $this->vardump_called = true;
        return $html;
    }

    public function dumpvar($mixed)
    {
        $this->vardump($mixed);
    }

    /** Whether to keep every query in $all_queries. Override to tie it to an application flag. */
    protected function should_record_queries(): bool
    {
        return (bool)$this->record_queries;
    }

    /**
     * Logs an error without the query's values: a query can carry personal data.
     * Override report_query_error() to send it somewhere else.
     */
    private function log_query_error(string $error, string $query): void
    {
        $caller = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            if (($frame['file'] ?? null) !== __FILE__) {
                $caller = $frame;
                break;
            }
        }

        $operation = 'UNKNOWN';
        if (preg_match('/^\s*([a-z]+)/i', $query, $matches)) {
            $operation = strtoupper($matches[1]);
        }

        $this->report_query_error($error, $operation, hash('sha256', $query), $caller['file'] ?? 'unknown', $caller['line'] ?? 0);
    }

    protected function report_query_error(string $error, string $operation, string $query_sha256, string $source, int $line): void
    {
        error_log(sprintf('[database-error] %s | operation=%s query_sha256=%s source=%s:%d', $error, $operation, $query_sha256, $source, $line));
    }

    private function throws(): bool
    {
        if ($this->throw_errors !== null) return (bool)$this->throw_errors;
        if (!class_exists(\mysqli_driver::class, false)) return true;
        return (bool)((new \mysqli_driver())->report_mode & MYSQLI_REPORT_STRICT);
    }

    /** The exception native mysqli would have thrown: same class, code, message and SQLSTATE. */
    private function convert(PDOException $e): Throwable
    {
        if (!class_exists(\mysqli_sql_exception::class, false)) return $e;
        list($sqlstate, $code, $message) = self::parts($e);
        $converted = new \mysqli_sql_exception($message, $code, $e);
        (new ReflectionProperty($converted, 'sqlstate'))->setValue($converted, $sqlstate);
        return $converted;
    }

    /** [SQLSTATE, driver error code, driver message] of a PDOException. */
    private static function parts(PDOException $e): array
    {
        $info = $e->errorInfo;
        if (is_array($info) && isset($info[1], $info[2])) {
            return [(string)($info[0] ?? 'HY000'), (int)$info[1], (string)$info[2]];
        }
        // "SQLSTATE[HY000] [2002] Connection refused"
        if (preg_match('/^SQLSTATE\[(\w+)\]\s*\[(\d+)\]\s*(.*)$/s', $e->getMessage(), $m)) {
            return [$m[1], (int)$m[2], $m[3]];
        }
        // PDO's own errors, e.g. HY093 for a missing or unknown parameter.
        return [is_array($info) && !empty($info[0]) ? (string)$info[0] : 'HY000', (int)$e->getCode(), $e->getMessage()];
    }

    private static function charset($encoding): string
    {
        $charset = strtolower(str_replace('-', '', (string)$encoding));
        return preg_match('/^[a-z0-9_]+$/', $charset) ? $charset : '';
    }
}
