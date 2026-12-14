<?php

namespace ThreeDevs\QuickPdoIntegrationTests;

use mysqli;
use mysqli_sql_exception;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;
use ThreeDevs\CallReturn\CallReturn;
use ThreeDevs\QuickPdo\EzSql;
use ThreeDevs\QuickPdo\QueryException;
use ThreeDevs\QuickPdo\QuickPdo;

/**
 * EzSql must behave like ezSQL_mysqli on native mysqli. Where native mysqli is
 * available, results are compared with it directly.
 *
 * Needs a disposable database: DB_DBNAME (phpunit.xml). Tables are created and dropped here.
 */
#[RequiresPhpExtension('mysqli')]
#[RequiresPhpExtension('pdo_mysql')]
class EzSqlTest extends TestCase
{
    private static ?mysqli $native = null;
    private EzSql $db;

    public static function setUpBeforeClass(): void
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        self::$native = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_DBNAME, (int)DB_PORT);
        self::$native->set_charset(DB_CHARACTER_ENCODING);
        self::$native->query('DROP TABLE IF EXISTS ezsql_types, ezsql_rows');
        self::$native->query("CREATE TABLE ezsql_types (
            id INT AUTO_INCREMENT PRIMARY KEY, i INT NULL, bi BIGINT UNSIGNED NULL, f FLOAT NULL, d DOUBLE NULL,
            dec2 DECIMAL(10,2) NULL, s VARCHAR(50) NULL, t TEXT NULL, dt DATETIME NULL, da DATE NULL,
            b BIT(3) NULL, bin VARBINARY(10) NULL, e ENUM('a','b') NULL, j JSON NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$native->query("INSERT INTO ezsql_types (i, bi, f, d, dec2, s, t, dt, da, b, bin, e, j) VALUES
            (1, 18446744073709551615, 1.1, 0.1, 2.50, 'x', 'text', '2026-01-02 03:04:05', '2026-01-02', b'101', X'00FF', 'a', '{\"a\":1}'),
            (-5, 0, 3.4e38, -1e300, -0.01, '', '', NULL, NULL, b'0', X'', 'b', NULL),
            (NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL)");
        self::$native->query("CREATE TABLE ezsql_rows (
            id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(20) NOT NULL UNIQUE, name VARCHAR(50) NULL, qty INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function tearDownAfterClass(): void
    {
        self::$native->query('DROP TABLE IF EXISTS ezsql_types, ezsql_rows');
        self::$native->close();
    }

    protected function setUp(): void
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        self::$native->query('TRUNCATE TABLE ezsql_rows');
        $this->db = self::connected();
    }

    private static function connected(): EzSql
    {
        $db = new EzSql(DB_USER, DB_PASSWORD, DB_DBNAME, DB_HOST.':'.DB_PORT, DB_CHARACTER_ENCODING);
        self::assertTrue($db->connect($db->dbuser, $db->dbpassword, $db->dbhost));
        self::assertTrue($db->select($db->dbname, $db->encoding));
        $db->query('SET SESSION sql_mode = ""');
        return $db;
    }

    /** Runs $test with error_log() going to a temp file; returns what was logged. */
    private static function capturingErrorLog(callable $test): string
    {
        $log = tempnam(sys_get_temp_dir(), 'ezsql-log-');
        $previousLog = ini_set('error_log', $log);
        try {
            $test();
            return (string)file_get_contents($log);
        } finally {
            ini_set('error_log', (string)$previousLog);
            @unlink($log);
        }
    }

    /** @return list<array<string, mixed>> */
    private static function nativeRows(string $sql): array
    {
        $rows = [];
        $result = self::$native->query($sql);
        while ($row = $result->fetch_object()) $rows[] = get_object_vars($row);
        return $rows;
    }

    public static function parityQueries(): iterable
    {
        yield 'all column types' => ['SELECT * FROM ezsql_types ORDER BY id'];
        yield 'expressions' => ["SELECT 1, 2.5, NULL, '', 'x' AS x, 1e300 AS big, -0.0 AS negz, CAST(1.5 AS FLOAT) AS fl, NOW() - INTERVAL 0 SECOND AS dt"];
        yield 'duplicate column names' => ['SELECT 1 AS a, 2 AS a, 3 AS b'];
        yield 'unnamed empty string column' => ["SELECT ''"];
        yield 'placeholder-like text is not parsed' => ["SELECT 1 AS `:x`, '?' AS q, 'a:b' AS `c?d` -- ?"];
        yield 'aggregates' => ['SELECT COUNT(*) AS n, SUM(i) AS s, AVG(f) AS a, MAX(dt) AS m FROM ezsql_types'];
        yield 'show' => ["SHOW VARIABLES LIKE 'character_set_%'"];
        yield 'session charset and collation' => ['SELECT @@collation_connection, @@character_set_client, @@character_set_results'];
    }

    #[DataProvider('parityQueries')]
    public function testRowsAreIdenticalToNativeMysqli(string $sql): void
    {
        self::assertSame(self::nativeRows($sql), $this->db->get_results($sql));
    }

    public function testGetVar(): void
    {
        self::assertSame('1', $this->db->get_var('SELECT i FROM ezsql_types WHERE id = 1'));
        self::assertNull($this->db->get_var("SELECT s FROM ezsql_types WHERE id = 2"), 'empty string becomes null');
        self::assertNull($this->db->get_var('SELECT i FROM ezsql_types WHERE id = 3'), 'NULL stays null');
        self::assertNull($this->db->get_var('SELECT i FROM ezsql_types WHERE id = 999'), 'no row gives null');
        self::assertSame('x', $this->db->get_var('SELECT i, s FROM ezsql_types ORDER BY id', 1, 0));
        self::assertSame('-5', $this->db->get_var('SELECT i FROM ezsql_types ORDER BY id', 0, 1));
        $this->db->query('SELECT s, i FROM ezsql_types ORDER BY id');
        self::assertSame('x', $this->db->get_var(), 'no query reads the last result');
    }

    public function testGetRow(): void
    {
        $sql = 'SELECT id, s FROM ezsql_types WHERE id = 1';
        self::assertSame(['id' => '1', 's' => 'x'], $this->db->get_row($sql));
        self::assertSame(['1', 'x'], $this->db->get_row($sql, EzSql::ARRAY_N));
        self::assertEquals((object)['id' => '1', 's' => 'x'], $this->db->get_row($sql, EzSql::OBJECT));
        self::assertSame(['id' => '2', 's' => ''], $this->db->get_row('SELECT id, s FROM ezsql_types ORDER BY id', EzSql::ARRAY_A, 1));
        self::assertSame([], $this->db->get_row('SELECT id FROM ezsql_types WHERE id = 999'));
        self::assertEquals(new stdClass(), $this->db->get_row('SELECT id FROM ezsql_types WHERE id = 999', EzSql::OBJECT));
        self::assertSame([], $this->db->get_row('SELECT id FROM ezsql_types WHERE id = 999', EzSql::ARRAY_N));
    }

    public function testDefaultReturnSetsTheRowShape(): void
    {
        $this->db->default_return = EzSql::OBJECT;
        self::assertEquals((object)['id' => '1'], $this->db->get_row('SELECT id FROM ezsql_types WHERE id = 1'));
        self::assertEquals([(object)['id' => '1'], (object)['id' => '2']], $this->db->get_results('SELECT id FROM ezsql_types WHERE id < 3 ORDER BY id'));
        self::assertSame(['id' => '1'], $this->db->get_row('SELECT id FROM ezsql_types WHERE id = 1', EzSql::ARRAY_A), 'a per-call output wins');
        $this->db->default_return = EzSql::ARRAY_N;
        self::assertSame([['1'], ['2']], $this->db->get_results('SELECT id FROM ezsql_types WHERE id < 3 ORDER BY id'));
    }

    public function testGetResults(): void
    {
        self::assertSame([], $this->db->get_results('SELECT id FROM ezsql_types WHERE id = 999'));
        self::assertNull($this->db->get_results('SELECT id FROM ezsql_types WHERE id = 999', null, EzSql::OBJECT), 'ezSQL returns null for no rows as objects');
        self::assertSame(
            ['x' => ['id' => '1', 's' => 'x'], '' => ['id' => '2', 's' => '']],
            $this->db->get_results('SELECT id, s FROM ezsql_types WHERE id < 3 ORDER BY id', 's')
        );
        self::assertSame(
            ['1' => ['k' => '1', 'v' => 'b']],
            $this->db->get_results("SELECT 1 AS k, 'a' AS v UNION ALL SELECT 1, 'b'", 'k'),
            'a later duplicate key replaces an earlier one'
        );
        self::assertSame([1 => ['1', 'x']], $this->db->get_results('SELECT id, s FROM ezsql_types WHERE id = 1', 'id', EzSql::ARRAY_N));
        $this->db->query('SELECT id FROM ezsql_types WHERE id < 3 ORDER BY id');
        self::assertSame([['id' => '1'], ['id' => '2']], $this->db->get_results(null, null, EzSql::ARRAY_A), 'no query reads the last result');
    }

    public function testGetCol(): void
    {
        self::assertSame(['x', null, null], $this->db->get_col('SELECT s FROM ezsql_types ORDER BY id'), "'' and NULL both become null");
        self::assertSame(['1', '2', '3'], $this->db->get_col('SELECT s, id FROM ezsql_types ORDER BY id', 1));
        self::assertSame([], $this->db->get_col('SELECT s FROM ezsql_types WHERE id = 999'));
    }

    public function testQueryPluck(): void
    {
        self::assertSame(3, $this->db->query_pluck('SELECT id, s FROM ezsql_types ORDER BY id'));
        self::assertSame([1 => 'x', 2 => '', 3 => null], $this->db->last_result);
        self::assertSame(['x' => 'x', '' => ''], $this->db->get_pluck('SELECT s FROM ezsql_types WHERE id < 3 ORDER BY id'));
        self::assertNull($this->db->get_pluck('SELECT s FROM ezsql_types WHERE id = 999'));
    }

    public function testQueryReturnValues(): void
    {
        self::assertSame(3, $this->db->query('SELECT * FROM ezsql_types'));
        self::assertSame(3, $this->db->num_rows);
        self::assertSame(2, $this->db->query("INSERT INTO ezsql_rows (code, name) VALUES ('a', 'A'), ('b', 'B')"));
        self::assertSame(1, $this->db->query("UPDATE ezsql_rows SET name = 'A2' WHERE code = 'a'"));
        self::assertSame(0, $this->db->query("UPDATE ezsql_rows SET name = 'A2' WHERE code = 'a'"), 'changed rows, not matched rows');
        self::assertSame(0, $this->db->rows_affected);
        self::assertSame(1, $this->db->query("INSERT INTO ezsql_rows (code) VALUES ('c') ON DUPLICATE KEY UPDATE qty = qty + 1"));
        self::assertSame(2, $this->db->query("INSERT INTO ezsql_rows (code) VALUES ('c') ON DUPLICATE KEY UPDATE qty = qty + 1"));
        self::assertSame(0, $this->db->query("INSERT INTO ezsql_rows (code) VALUES ('c') ON DUPLICATE KEY UPDATE qty = qty"));
        self::assertSame(0, $this->db->query('SET @ezsql_x = 1'));
        self::assertSame(2, $this->db->query("DELETE FROM ezsql_rows WHERE code IN ('a', 'b')"));
        self::assertNull($this->db->last_result, 'a statement without rows leaves no result');
    }

    public function testInsertIdIsSetOnlyByInsertOrReplaceAndPersists(): void
    {
        $this->db->query("INSERT INTO ezsql_rows (code) VALUES ('a')");
        $id = $this->db->insert_id;
        self::assertIsInt($id);
        self::assertGreaterThan(0, $id);
        $this->db->query('SELECT 1');
        $this->db->query("UPDATE ezsql_rows SET qty = 5");
        $this->db->flush();
        self::assertSame($id, $this->db->insert_id);
        $this->db->query("  replace INTO ezsql_rows (id, code) VALUES ({$id}, 'a2')");
        self::assertSame($id, $this->db->insert_id);
        $this->db->query("INSERT IGNORE INTO ezsql_rows (code) VALUES ('a2')");
        self::$native->query("INSERT IGNORE INTO ezsql_rows (code) VALUES ('a2')");
        self::assertSame(self::$native->insert_id, $this->db->insert_id, 'an ignored insert gives the same id as mysqli');
    }

    public function testInsertUpdate(): void
    {
        $ret = $this->db->insert_update('ezsql_rows', ['code' => "O'Brien\\", 'name' => null, 'qty' => true]);
        self::assertSame([], $ret['error']);
        self::assertSame($this->db->insert_id, $ret['success']);
        self::assertSame("INSERT INTO ezsql_rows(`code`,`name`,`qty`) VALUES('O\\'Brien\\\\', null, '1')", $this->db->last_query);
        $id = $ret['success'];
        self::assertSame(['code' => "O'Brien\\", 'name' => null, 'qty' => '1'], $this->db->get_row("SELECT code, name, qty FROM ezsql_rows WHERE id = {$id}"));

        $ret = $this->db->insert_update('ezsql_rows', ['name' => ['a', 'b'], 'qty' => false], "id = {$id}");
        self::assertSame(['error' => [], 'success' => true], $ret);
        self::assertSame("UPDATE ezsql_rows SET `name`='a,b', `qty`='' WHERE id = {$id}", $this->db->last_query);

        $ret = $this->db->insert_update('ezsql_rows', ['name' => 'a,b'], "id = {$id}");
        self::assertSame(['error' => [], 'success' => 0], $ret, 'an UPDATE that changes nothing reports success 0');

        $ret = $this->db->insert_update('ezsql_rows', ['code' => 'n', 'name' => null], '', true);
        self::assertSame("INSERT INTO ezsql_rows(`code`) VALUES('n')", $this->db->last_query);
        self::assertGreaterThan($id, $ret['success']);
    }

    public function testQueryInsertReplaceAndUpdateDelete(): void
    {
        $ret = $this->db->query_insert_replace("INSERT INTO ezsql_rows (code) VALUES ('a')");
        self::assertSame(['error' => [], 'success' => $this->db->insert_id], $ret);
        self::assertSame(['error' => [], 'success' => 1], $this->db->query_update_delete("UPDATE ezsql_rows SET qty = 3"));
        self::assertSame(['error' => [], 'success' => 0], $this->db->query_update_delete("UPDATE ezsql_rows SET qty = 3"));
        self::assertSame(['error' => [], 'success' => 0], $this->db->query_insert_replace("INSERT IGNORE INTO ezsql_rows (code) VALUES ('a')"));
    }

    public function testEscapeMatchesMysqliRealEscapeString(): void
    {
        $samples = ["", "plain", "O'Brien", 'a"b', "back\\slash", "nul\0byte", "ctrl-z\x1a", "line\nbreak\r", "বাংলা", "emoji 😀",
            "\xC3\x28", "\xF0\x28\x8C\xBC", "\xE0\x80\xAF", "%_", "`tick`", "'; DROP TABLE x; --", str_repeat("'\\", 50)];
        mt_srand(20261213);
        for ($i = 0; $i < 5000; $i++) {
            $len = mt_rand(0, 40);
            $s = '';
            for ($j = 0; $j < $len; $j++) $s .= chr(mt_rand(0, 255));
            $samples[] = $s;
        }
        $mismatches = 0;
        foreach ($samples as $s) {
            if ($this->db->escape($s) !== self::$native->real_escape_string($s)) $mismatches++;
        }
        self::assertSame(0, $mismatches);
        self::assertSame('12', $this->db->escape(12));
        self::assertSame('', $this->db->escape(null));
    }

    public function testDeepEscape(): void
    {
        self::assertSame(['a' => "O\\'B", 'b' => ['c' => "x\\\"y", 'd' => '1']], $this->db->deep_escape(['a' => "O'B", 'b' => ['c' => 'x"y', 'd' => 1]]));
        self::assertSame("O\\'B", $this->db->deep_escape("O'B"));
    }

    public function testConnectsLazilyOnFirstQueryOrEscape(): void
    {
        $db = new EzSql(DB_USER, DB_PASSWORD, DB_DBNAME, DB_HOST.':'.DB_PORT, DB_CHARACTER_ENCODING);
        self::assertNull($db->dbh);
        self::assertSame("a\\'b", $db->escape("a'b"));
        self::assertNotNull($db->dbh);

        $db = new EzSql(DB_USER, DB_PASSWORD, DB_DBNAME, DB_HOST.':'.DB_PORT, DB_CHARACTER_ENCODING);
        self::assertSame(DB_DBNAME, $db->get_var('SELECT DATABASE()'));
        self::assertSame(self::nativeRows('SELECT @@collation_connection AS c')[0]['c'], $db->get_var('SELECT @@collation_connection'));
    }

    public function testDisconnectAndQuickConnect(): void
    {
        $this->db->query('SET @ezsql_session = 1');
        self::assertSame(2, $this->db->count(false));
        $this->db->disconnect();
        self::assertNull($this->db->dbh);
        self::assertSame(0, $this->db->count(false));
        self::assertTrue($this->db->quick_connect($this->db->dbuser, $this->db->dbpassword, $this->db->dbname, $this->db->dbhost, $this->db->dbport, $this->db->encoding));
        self::assertNull($this->db->get_var('SELECT @ezsql_session'), 'a new session');
        self::assertSame(DB_DBNAME, $this->db->get_var('SELECT DATABASE()'));
        $this->db->disconnect();
        self::assertSame('1', $this->db->get_var('SELECT 1'), 'reconnects lazily after disconnect');
    }

    public function testCountsAndRecordsQueries(): void
    {
        $before = $this->db->num_queries;
        $this->db->record_queries = true;
        $this->db->get_var('SELECT 1');
        $this->db->get_row('SELECT 2');
        self::assertSame($before + 2, $this->db->count());
        self::assertSame('SELECT 2', $this->db->last_query);
        self::assertCount(2, $this->db->all_queries);
        self::assertSame('SELECT 1', $this->db->all_queries[0]['query']);
        self::assertSame(__FILE__, $this->db->all_queries[0]['source'][2]['file']);
        self::assertSame(['2'], $this->db->get_col_info('name'), 'col_info describes the last result');
    }

    public function testErrorsThrowLikeMysqli(): void
    {
        foreach (['SELECT * FROM ezsql_missing', 'SELEC 1', 'SELECT 1; SELECT 2', "INSERT INTO ezsql_rows (code) VALUES ('d'), ('d')"] as $sql) {
            $native = null;
            try { self::$native->query($sql); } catch (mysqli_sql_exception $e) { $native = [$e->getCode(), $e->getMessage(), $e->getSqlState()]; }
            try {
                $this->db->query($sql);
                self::fail("No exception for: {$sql}");
            } catch (QueryException $e) {
                self::assertSame($native, [$e->getCode(), $e->getMessage(), $e->getSqlState()], $sql);
                self::assertInstanceOf(\PDOException::class, $e, 'a QueryException is a PDOException');
                self::assertSame([$e->getSqlState(), $e->getCode(), $e->getMessage()], $e->errorInfo);
                self::assertInstanceOf(\PDOException::class, $e->getPrevious());
            }
        }
        self::assertSame([], $this->db->captured_errors, 'a thrown error is not recorded, as with mysqli');
        self::assertNull($this->db->last_error);

        $nativeEmpty = null;
        try { self::$native->query(''); } catch (\ValueError $e) { $nativeEmpty = \ValueError::class; }
        self::assertSame(\ValueError::class, $nativeEmpty);
        $this->expectException(\ValueError::class);
        $this->db->query('   ');
    }

    public function testSilentModeReturnsFalseAndRecordsTheError(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'ezsql-log-');
        $previousLog = ini_set('error_log', $log);
        $this->db->throw_errors = false;
        try {
            self::assertFalse($this->db->query('SELECT * FROM ezsql_missing'));
            self::assertSame("Table '".DB_DBNAME.".ezsql_missing' doesn't exist", $this->db->last_error);
            self::assertSame([['error_str' => $this->db->last_error, 'query' => 'SELECT * FROM ezsql_missing']], $this->db->captured_errors);
            self::assertNull($this->db->get_var('SELECT nope FROM ezsql_missing'));
            $this->db->query("INSERT INTO ezsql_rows (code) VALUES ('d')");
            $ret = $this->db->insert_update('ezsql_rows', ['code' => 'd']);
            self::assertSame(0, $ret['success']);
            self::assertCount(3, $ret['error'], 'ezSQL returns every error captured so far');
            self::assertStringContainsString('Duplicate entry', end($ret['error']));
            self::assertFalse($this->db->query_pluck('SELECT * FROM ezsql_missing'));
            $contents = (string)file_get_contents($log);
            self::assertSame(3, substr_count($contents, '[database-error]'), 'query_pluck errors are not logged, as in ezSQL');
            self::assertStringContainsString('operation=INSERT', $contents);
            self::assertStringNotContainsString('ezsql_rows(`code`)', $contents, 'the query stays out of the log');
        } finally {
            ini_set('error_log', (string)$previousLog);
            @unlink($log);
        }
        // Errors throw by default, whatever mysqli's report mode is.
        self::assertTrue((new EzSql())->throw_errors);
        $this->db->throw_errors = true;
        $previous = (new \mysqli_driver())->report_mode;
        mysqli_report(MYSQLI_REPORT_OFF);
        try {
            $this->expectException(QueryException::class);
            $this->db->query('SELECT * FROM ezsql_missing');
        } finally {
            mysqli_report($previous);
        }
    }

    public function testConnectionErrors(): void
    {
        $native = null;
        try { new mysqli(DB_HOST, DB_USER, 'wrong-password', '', (int)DB_PORT); } catch (mysqli_sql_exception $e) { $native = [$e->getCode(), $e->getMessage()]; }
        $db = new EzSql(DB_USER, 'wrong-password', DB_DBNAME, DB_HOST.':'.DB_PORT, DB_CHARACTER_ENCODING);
        try {
            $db->connect($db->dbuser, $db->dbpassword, $db->dbhost);
            self::fail('No exception for a wrong password');
        } catch (QueryException $e) {
            self::assertSame($native, [$e->getCode(), $e->getMessage()]);
        }
        $db->throw_errors = false;
        $logged = self::capturingErrorLog(function () use ($db, $native) {
            self::assertFalse($db->connect($db->dbuser, $db->dbpassword, $db->dbhost));
            self::assertSame($native[1], $db->last_error);
            self::assertFalse($db->query('SELECT 1'), 'a query without a connection returns false in silent mode');
            self::assertFalse($db->select('', ''));
            self::assertFalse((new EzSql())->connect());
        });
        self::assertStringContainsString('Access denied', $logged);
        self::assertStringContainsString('operation=CONNECT', $logged);
        // ezSQL logs select() errors as operation SELECT (its pattern stops at the underscore).
        self::assertStringContainsString('Database connection is not active | operation=SELECT query_sha256='.hash('sha256', 'SELECT_DATABASE'), $logged);

        try {
            $this->db->select('ezsql_no_such_database', '');
            self::fail('No exception for an unknown database');
        } catch (QueryException $e) {
            self::assertSame(1049, $e->getCode());
        }
    }

    public function testUnknownCharsetIsSkippedLikeEzsql(): void
    {
        $db = new EzSql(DB_USER, DB_PASSWORD, DB_DBNAME, DB_HOST.':'.DB_PORT, 'no-such-charset');
        self::assertTrue($db->connect($db->dbuser, $db->dbpassword, $db->dbhost));
        self::assertTrue($db->select($db->dbname, $db->encoding));
        self::assertSame('1', $db->get_var('SELECT 1'));
    }

    public function testLocksStayOnTheSameConnection(): void
    {
        self::assertSame('1', $this->db->get_var("SELECT GET_LOCK('ezsql_test_lock', 0)"));
        self::assertSame($this->db->get_var('SELECT CONNECTION_ID()'), self::nativeRows("SELECT IS_USED_LOCK('ezsql_test_lock') AS c")[0]['c']);
        self::assertSame('1', $this->db->get_var("SELECT RELEASE_LOCK('ezsql_test_lock')"));
    }

    public function testRawTransactionsWork(): void
    {
        $this->db->query('SET autocommit = 0');
        $this->db->query('START TRANSACTION');
        $this->db->query("INSERT INTO ezsql_rows (code) VALUES ('t')");
        self::assertSame([], self::nativeRows("SELECT code FROM ezsql_rows WHERE code = 't'"), 'not visible before COMMIT');
        $this->db->query('ROLLBACK');
        $this->db->query('SET autocommit = 1');
        self::assertNull($this->db->get_var("SELECT code FROM ezsql_rows WHERE code = 't'"));
    }

    public function testSubclassesWrittenForEzsqlCanOverrideQuery(): void
    {
        // QuickPdo declares query()'s three parameters, so an override accepts them too.
        $db = new class(DB_USER, DB_PASSWORD, DB_DBNAME, DB_HOST.':'.DB_PORT, DB_CHARACTER_ENCODING) extends EzSql {
            public array $seen = [];
            public function query($sql, $params = [], $query_return = null)
            {
                $this->seen[] = $sql;
                return parent::query($sql, $params, $query_return);
            }
        };
        self::assertSame('2', $db->get_var('SELECT 2'));
        $db->insert_update('ezsql_rows', ['code' => 's']);
        self::assertSame('3', $db->get_var('SELECT ?', params: [3]));
        self::assertSame('4', $db->get_var('SELECT 4', params: []));
        self::assertSame(['SELECT 2', "INSERT INTO ezsql_rows(`code`) VALUES('s')", 'SELECT 4'], $db->seen, 'a query with params does not go through query()');
    }

    public function testParamsBindByNameOrPosition(): void
    {
        $tricky = "O'Brien\\ \"; DROP TABLE ezsql_rows; -- ? :x";
        self::assertSame(['a' => $tricky, 'b' => '5', 'n' => null], $this->db->get_row('SELECT :a AS a, :b AS b, :n AS n', params: ['a' => $tricky, ':b' => 5, 'n' => null]));
        self::assertSame(['x', null], $this->db->get_row('SELECT ? AS a, ? AS b', EzSql::ARRAY_N, params: ['x', null]));
        self::assertSame('SELECT ? AS a, ? AS b', $this->db->last_query, 'last_query keeps the placeholders, not the values');
        self::assertSame('x', $this->db->get_var('SELECT s FROM ezsql_types WHERE id = :id', params: ['id' => 1]));
        self::assertSame(['1', '2'], $this->db->get_col('SELECT id FROM ezsql_types WHERE id IN (?, ?) ORDER BY id', params: [1, '2']));
        self::assertSame(['x' => ['id' => '1', 's' => 'x']], $this->db->get_results('SELECT id, s FROM ezsql_types WHERE s = ?', 's', params: ['x']));
        self::assertEquals([(object)['id' => '2']], $this->db->get_results('SELECT id FROM ezsql_types WHERE id = ?', null, EzSql::OBJECT, [2]));
        self::assertSame(['k' => 'v'], $this->db->get_pluck('SELECT ? AS a, ? AS b', params: ['k', 'v']));
        self::assertSame(['q' => '?', 'c' => ':x', 'v' => 'v'], $this->db->get_row("SELECT '?' AS q, ':x' AS c, ? AS v", params: ['v']), 'placeholders inside quotes are text');
        self::assertSame('?', $this->db->get_var("SELECT '?'", params: []), 'empty params: SQL is sent as written');
        self::assertSame('0', $this->db->get_var('SELECT COUNT(*) FROM ezsql_types WHERE s = ?', params: ["x' OR '1'='1"]), 'a value is never read as SQL');
    }

    public function testParamsGiveTheSameResultAsEscapedValues(): void
    {
        $samples = ['', 'plain', "O'Brien", 'a"b', "back\\slash", "nul\0byte", "ctrl-z\x1a", "line\nbreak\r", 'বাংলা', 'emoji 😀',
            '%_', '`tick`', "'; DROP TABLE x; --", str_repeat("'\\", 50), '?', ':name', '12', '-0', '1e3'];
        foreach ($samples as $s) {
            self::assertSame($this->db->get_var("SELECT '".$this->db->escape($s)."'"), $this->db->get_var('SELECT ?', params: [$s]), bin2hex($s));
        }
    }

    public function testParamTypes(): void
    {
        self::assertSame(['2', '3'], $this->db->get_col('SELECT id FROM ezsql_types ORDER BY id LIMIT ? OFFSET ?', params: [2, 1]), 'an int is sent unquoted, so LIMIT works');
        self::assertSame(['t' => '1', 'f' => '0', 'fl' => '1.5', 'n' => '1'], $this->db->get_row('SELECT ? AS t, ? AS f, ? AS fl, ? IS NULL AS n', params: [true, false, 1.5, null]));
        $stringable = new class { public function __toString(): string { return "it's text"; } };
        self::assertSame("it's text", $this->db->get_var('SELECT ?', params: [$stringable]));
    }

    public function testParamsInWrites(): void
    {
        $ret = $this->db->query_insert_replace('INSERT INTO ezsql_rows (code, name, qty) VALUES (:code, :name, :qty)', ['code' => "a'1", 'name' => null, 'qty' => 3]);
        self::assertSame(['error' => [], 'success' => $this->db->insert_id], $ret);
        self::assertGreaterThan(0, $ret['success']);
        self::assertSame(['code' => "a'1", 'name' => null, 'qty' => '3'], $this->db->get_row('SELECT code, name, qty FROM ezsql_rows WHERE id = ?', params: [$ret['success']]));
        self::assertSame(['error' => [], 'success' => 1], $this->db->query_update_delete('UPDATE ezsql_rows SET qty = ? WHERE code = ?', [4, "a'1"]));
        self::assertSame(['error' => [], 'success' => 0], $this->db->query_update_delete('UPDATE ezsql_rows SET qty = ? WHERE code = ?', [4, "a'1"]), 'changed rows, as without params');
        self::assertSame(['error' => [], 'success' => 1], $this->db->query_update_delete('DELETE FROM ezsql_rows WHERE code = ?', ["a'1"]));
    }

    public function testParamPlaceholdersInStringBuiltSql(): void
    {
        $tricky = "O'Brien\\ \"; DROP TABLE ezsql_rows; -- ?";
        self::assertSame($tricky, $this->db->get_var('SELECT '.EzSql::param($tricky)));
        self::assertMatchesRegularExpression('/^SELECT :ezp[0-9a-f]{8}_\d+$/', $this->db->last_query, 'last_query keeps the placeholder');
        self::assertSame('x', $this->db->get_var('SELECT s FROM ezsql_types WHERE id = '.EzSql::param(1)));
        self::assertSame('0', $this->db->get_var("SELECT '05' = ".EzSql::param(5)), 'a number is sent quoted, as the escaped literal was');
        self::assertSame(['n' => '', 't' => '1', 'f' => ''], $this->db->get_row('SELECT '.EzSql::param(null).' AS n, '.EzSql::param(true).' AS t, '.EzSql::param(false).' AS f'));
        self::assertSame(['1', '2'], $this->db->get_col('SELECT id FROM ezsql_types WHERE id IN ('.EzSql::param_list([1, '2']).') ORDER BY id'));
        self::assertSame($this->db->get_col("SELECT id FROM ezsql_types WHERE s IN ('')"), $this->db->get_col('SELECT id FROM ezsql_types WHERE s IN ('.EzSql::param_list([]).')'), "an empty list is IN (''), as before");
        self::assertSame(':ezp1', $this->db->get_var("SELECT ':ezp1' -- :ezp2"), 'placeholder text in a value or comment is left alone');

        $condition = ' WHERE s = '.EzSql::param('x');
        self::assertSame('1', $this->db->get_var('SELECT COUNT(*) FROM ezsql_types'.$condition));
        self::assertSame(['id' => '1'], $this->db->get_row('SELECT id FROM ezsql_types'.$condition), 'one condition can be used by several queries');
        $other = new EzSql(DB_USER, DB_PASSWORD, DB_DBNAME, DB_HOST.':'.DB_PORT, DB_CHARACTER_ENCODING);
        self::assertSame('1', $other->get_var('SELECT id FROM ezsql_types'.$condition), 'and on another connection');
        self::assertSame(['a' => 'x', 'b' => 'y'], $this->db->get_row('SELECT :a AS a, '.EzSql::param('y').' AS b', params: ['a' => 'x']), 'together with $params');

        $ret = $this->db->insert_update('ezsql_rows', ['code' => 'p', 'name' => "it's"]);
        self::assertSame(['error' => [], 'success' => true], $this->db->insert_update('ezsql_rows', ['qty' => 2], 'code = '.EzSql::param('p')));
        self::assertSame('2', $this->db->get_var('SELECT qty FROM ezsql_rows WHERE id = '.EzSql::param($ret['success'])));
        self::assertSame(['error' => [], 'success' => 1], $this->db->query_update_delete('DELETE FROM ezsql_rows WHERE id = '.EzSql::param($ret['success'])));
    }

    public function testParamGivesTheSameResultAsEscapedLiterals(): void
    {
        $samples = ['', 'plain', "O'Brien", 'a"b', "back\\slash", "nul\0byte", "ctrl-z\x1a", "line\nbreak\r", 'বাংলা', 'emoji 😀',
            '%_', '`tick`', "'; DROP TABLE x; --", str_repeat("'\\", 50), '?', ':name', ':ezp1', '12', '-0', '1e3'];
        foreach ($samples as $s) {
            $literal = "SELECT '".$this->db->escape($s)."'";
            $bound = 'SELECT '.EzSql::param($s);
            self::assertSame($this->db->get_var($literal), $this->db->get_var($bound), bin2hex($s));
            self::assertSame($literal, EzSql::interpolate($bound), 'interpolate() writes the value as escape() would: '.bin2hex($s));
        }
        $inQuotes = "SELECT ':ezp1', ".EzSql::param('x')." -- ".EzSql::param('y');
        self::assertMatchesRegularExpression("/^SELECT ':ezp1', 'x' -- :ezp[0-9a-f]{8}_\d+$/", EzSql::interpolate($inQuotes), 'quoted text and comments stay as they are');
    }

    public function testParamMistakesFailLoudly(): void
    {
        try {
            $this->db->get_var("SELECT '".EzSql::param('x')."'");
            self::fail('A placeholder inside quotes must not run as text');
        } catch (\LogicException $e) {
            self::assertStringContainsString('inside quotes', $e->getMessage());
        }
        self::assertSame(1, preg_match('/^:ezp[0-9a-f]{8}_\d+$/', EzSql::param('x')), 'placeholder names cannot be guessed, so typed text never matches one');
        $sqlText = 'SELECT 1 WHERE id = '.EzSql::param(5);
        self::assertSame($sqlText, $this->db->get_var("SELECT '".$this->db->escape($sqlText)."'"), 'SQL text stored as a value is left alone');
        $first = EzSql::param('old');
        $reused = EzSql::param('reused');
        for ($i = 0; $i < EzSql::REGISTERED_LIMIT; $i++) {
            EzSql::param($i);
            if ($i % 10000 === 0) self::assertSame('reused', $this->db->get_var('SELECT '.$reused));
        }
        self::assertSame('reused', $this->db->get_var('SELECT '.$reused), 'a value that queries keep using is kept');
        $this->expectException(\LogicException::class);
        $this->db->get_var('SELECT '.$first);
    }

    public function testParamWithAnArrayBehavesLikeStringConversion(): void
    {
        $warning = null;
        set_error_handler(function ($no, $str) use (&$warning) { $warning = $str; return true; });
        try {
            $placeholder = EzSql::param(['a']);
        } finally {
            restore_error_handler();
        }
        self::assertSame('Array to string conversion', $warning);
        self::assertSame('Array', $this->db->get_var('SELECT '.$placeholder));
    }

    public function testParamErrors(): void
    {
        try {
            $this->db->get_var('SELECT * FROM ezsql_missing WHERE id = ?', params: [1]);
            self::fail('No exception for a missing table');
        } catch (QueryException $e) {
            self::assertSame([1146, '42S02'], [$e->getCode(), $e->getSqlState()]);
        }
        foreach (['SELECT ?, ?' => ['a'], 'SELECT ?' => ['a', 'b'], 'SELECT :a' => ['b' => 1], 'SELECT :a, ?' => ['a' => 1, 2]] as $sql => $params) {
            try {
                $this->db->get_var($sql, params: $params);
                self::fail("No exception for: {$sql}");
            } catch (QueryException $e) {
                self::assertSame('HY093', $e->getSqlState(), $sql);
                self::assertStringContainsString('Invalid parameter number', $e->getMessage(), $sql);
            }
        }

        $this->db->throw_errors = false;
        $logged = self::capturingErrorLog(function () {
            self::assertNull($this->db->get_var('SELECT :a', params: ['b' => 1]));
            self::assertStringContainsString('parameter was not defined', $this->db->last_error);
            $ret = $this->db->query_update_delete('UPDATE ezsql_missing SET a = ?', [1]);
            self::assertSame(0, $ret['success']);
            self::assertStringContainsString("ezsql_missing' doesn't exist", end($ret['error']));
        });
        self::assertSame(2, substr_count($logged, '[database-error]'));

        foreach (['an array value' => fn() => $this->db->get_var('SELECT ?', params: [[1, 2]]), 'params without a query' => fn() => $this->db->get_row(null, params: [1])] as $case => $call) {
            try {
                $call();
                self::fail("No exception for {$case}");
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testQueryErrorLogIsReachableByReflection(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'ezsql-log-');
        $previousLog = ini_set('error_log', $log);
        try {
            $db = (new \ReflectionClass(EzSql::class))->newInstanceWithoutConstructor();
            (new ReflectionMethod(EzSql::class, 'log_query_error'))->invoke($db, 'Column answer cannot be null', "INSERT INTO surveys (answer) VALUES ('private')");
            $contents = (string)file_get_contents($log);
            self::assertStringContainsString('[database-error] Column answer cannot be null | operation=INSERT query_sha256=', $contents);
            self::assertStringNotContainsString('private', $contents);
        } finally {
            ini_set('error_log', (string)$previousLog);
            @unlink($log);
        }
    }

    public function testGetSetAndHelpers(): void
    {
        self::assertSame("a = 'O\\'B', b = NOW(), c = NULL, d = '1', e = '0'", $this->db->get_set(['a' => "O'B", 'b' => 'NOW()', 'c' => 'NULL', 'd' => true, 'e' => 'false']));
        self::assertSame(['db.example', 3307], $this->db->get_host_port('db.example:3307'));
        self::assertSame(['db.example', 3306], $this->db->get_host_port('db.example', 3306));
        self::assertSame('NOW()', $this->db->sysdate());
    }

    public function testIsAQuickPdoOnTheSameConnectionAndTransaction(): void
    {
        self::assertInstanceOf(QuickPdo::class, $this->db);
        self::assertSame($this->db->dbh, $this->db->getPDO());

        $this->db->query('START TRANSACTION');
        self::assertTrue($this->db->insert('ezsql_rows', ['code' => 'qp', 'qty' => 7])->is_success());
        self::assertSame('7', $this->db->get_var("SELECT qty FROM ezsql_rows WHERE code = 'qp'"), 'an ezSQL getter sees the QuickPdo insert');
        self::assertSame([], self::nativeRows("SELECT code FROM ezsql_rows WHERE code = 'qp'"), 'not committed yet: one transaction');
        self::assertSame(1, $this->db->update('ezsql_rows', ['qty' => 8], 'code = :c', ['c' => 'qp'])->get_data());
        self::assertSame(['qty' => '8'], $this->db->selectAssoc("SELECT qty FROM ezsql_rows WHERE code = 'qp'", [], true)->get_data());
        $this->db->query('ROLLBACK');
        self::assertNull($this->db->get_var("SELECT qty FROM ezsql_rows WHERE code = 'qp'"), 'the rollback undid the QuickPdo writes too');
    }

    public function testQuickPdoMethodsGetThisConnectionsFlags(): void
    {
        $sql = 'SELECT id, i, f, d, dec2, s, dt FROM ezsql_types ORDER BY id';
        self::assertSame(self::nativeRows($sql), $this->db->selectAssoc($sql)->get_data(), 'every value as mysqli returns it: strings, NULL stays null');
        self::assertSame([1 => '1', 2 => '-5'], $this->db->selectKeyPair('SELECT id, i FROM ezsql_types WHERE id IN (:a, :b) ORDER BY id', ['a' => 1, 'b' => 2])->get_data());
        self::assertTrue((bool)$this->db->getPDO()->getAttribute(PDO::ATTR_EMULATE_PREPARES));
        self::assertTrue($this->db->selectAssoc('SELECT 1; SELECT 2')->is_error(), 'one statement per query, as mysqli::query()');
    }

    public function testQuickPdoErrorsStayCallReturnErrorsWhileEzsqlMethodsThrow(): void
    {
        $ret = $this->db->selectAssoc('SELECT * FROM ezsql_no_such_table');
        self::assertTrue($ret->is_error());
        self::assertStringContainsString("doesn't exist", implode(' ', $ret->get_error_message()));
        $this->expectException(QueryException::class);
        $this->db->get_results('SELECT * FROM ezsql_no_such_table');
    }

    public function testQueryIsEzsqlsAndQuickQueryIsQuickPdos(): void
    {
        self::assertSame(2, $this->db->query('SELECT id FROM ezsql_types WHERE id IN (1, 2)'));
        self::assertSame(1, $this->db->query('SELECT id FROM ezsql_types WHERE id = ?', [2]), 'an array in second place is bound');
        self::assertSame(3, $this->db->query('SELECT id FROM ezsql_types WHERE id <= 3', 'not an array'), 'anything else in second place is ignored, as ezSQL did');
        $ret = $this->db->query('SELECT s FROM ezsql_types WHERE id = :id', ['id' => 1], QuickPdo::QUERY_RETURN_DATA);
        self::assertInstanceOf(CallReturn::class, $ret, 'with a QUERY_RETURN_* mode it is QuickPdo\'s query()');
        self::assertSame([['s' => 'x']], $ret->get_data());
        self::assertSame([['s' => 'x']], $this->db->quickQuery('SELECT s FROM ezsql_types WHERE id = :id', ['id' => 1], QuickPdo::QUERY_RETURN_DATA)->get_data());
    }

    public function testQuickPdoMethodsConnectLazilyLikeEzsql(): void
    {
        $db = new EzSql(DB_USER, DB_PASSWORD, DB_DBNAME, DB_HOST.':'.DB_PORT, DB_CHARACTER_ENCODING);
        self::assertNull($db->dbh);
        self::assertSame(['x'], $db->selectColumn('SELECT s FROM ezsql_types WHERE id = 1')->get_data());
        self::assertInstanceOf(PDO::class, $db->dbh);
        self::assertSame($db->dbh, $db->getPDO());
        $db->closeConnection();
        self::assertNull($db->dbh, 'closeConnection() is disconnect()');
        self::assertSame('x', $db->get_var('SELECT s FROM ezsql_types WHERE id = 1'), 'the next query reconnects');
    }
}
