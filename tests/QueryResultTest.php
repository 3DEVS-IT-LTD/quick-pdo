<?php

namespace ThreeDevs\QuickPdoIntegrationTests;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ThreeDevs\CallReturn\CallReturn;
use ThreeDevs\QuickPdo\EzSql;
use ThreeDevs\QuickPdo\QueryException;
use ThreeDevs\QuickPdo\QuickPdo;

/** orThrow() and transaction(), on both QuickPdo and EzSql. Needs a disposable database: DB_DBNAME (phpunit.xml). */
class QueryResultTest extends TestCase
{
    public static function connections(): array
    {
        return ['QuickPdo' => [QuickPdo::class], 'EzSql' => [EzSql::class]];
    }

    private static function open(string $class): QuickPdo
    {
        if ($class === EzSql::class) {
            $db = new EzSql(DB_USER, DB_PASSWORD, DB_DBNAME, DB_HOST.':'.DB_PORT, DB_CHARACTER_ENCODING);
        } else {
            $db = new QuickPdo(DB_USER, DB_PASSWORD, DB_DBNAME, DB_HOST, DB_PORT, DB_CHARACTER_ENCODING);
            self::assertTrue($db->connect());
        }
        $db->getPDO()->exec('DROP TABLE IF EXISTS result_rows');
        $db->getPDO()->exec('CREATE TABLE result_rows (id INT PRIMARY KEY, name VARCHAR(50) NULL) ENGINE=InnoDB');
        $db->getPDO()->exec("INSERT INTO result_rows VALUES (1, 'one')");
        return $db;
    }

    private static function names(QuickPdo $db): array
    {
        return $db->selectColumn('SELECT name FROM result_rows ORDER BY id')->orThrow()->get_data();
    }

    #[DataProvider('connections')]
    public function testOrThrowReturnsTheResultOfASuccessfulQuery(string $class): void
    {
        $db = self::open($class);
        $ret = $db->selectObject('SELECT * FROM result_rows WHERE id = :id', ['id' => 1], true);

        self::assertInstanceOf(CallReturn::class, $ret);
        self::assertNull($ret->getException());
        self::assertSame($ret, $ret->orThrow());
        self::assertSame('one', $ret->get_data()->name);
    }

    #[DataProvider('connections')]
    public function testEveryMethodReportsItsErrorAndThrowsItOnRequest(string $class): void
    {
        $db = self::open($class);
        $results = [
            1062 => [
                $db->insert('result_rows', ['id' => 1, 'name' => 'again']),
                $db->insert_multiple('result_rows', [['id' => 1, 'name' => 'again']]),
            ],
            1146 => [
                $db->quickQuery('SELECT * FROM result_missing'),
                $db->selectAssoc('SELECT * FROM result_missing'),
                $db->update('result_missing', ['name' => 'x']),
                $db->delete('result_missing'),
            ],
        ];
        foreach ($results as $code => $failed) {
            foreach ($failed as $ret) {
                self::assertTrue($ret->is_error());
                self::assertStringStartsWith('SQLSTATE[', $ret->get_error_message()[0]);
                try {
                    $ret->orThrow();
                    self::fail('orThrow() did not throw');
                } catch (QueryException $e) {
                    self::assertSame($code, $e->getCode());
                    self::assertSame($code === 1062 ? '23000' : '42S02', $e->getSqlState());
                    self::assertInstanceOf(PDOException::class, $e->getPrevious());
                }
            }
        }
    }

    #[DataProvider('connections')]
    public function testAnErrorThatIsNotFromTheServerIsThrownToo(string $class): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('No data provided');
        self::open($class)->insert_multiple('result_rows', [])->orThrow();
    }

    #[DataProvider('connections')]
    public function testTransactionCommitsAndReturnsTheResult(string $class): void
    {
        $db = self::open($class);
        $result = $db->transaction(static function (QuickPdo $db): string {
            $db->insert('result_rows', ['id' => 2, 'name' => 'two'])->orThrow();
            return 'done';
        });

        self::assertSame('done', $result);
        self::assertFalse($db->getPDO()->inTransaction());
        self::assertSame(['one', 'two'], self::names($db));
    }

    #[DataProvider('connections')]
    public function testTransactionRollsBackWhenAQueryThrows(string $class): void
    {
        $db = self::open($class);
        try {
            $db->transaction(static function (QuickPdo $db): void {
                $db->insert('result_rows', ['id' => 2, 'name' => 'two'])->orThrow();
                $db->insert('result_rows', ['id' => 1, 'name' => 'again'])->orThrow();
            });
            self::fail('transaction() did not throw');
        } catch (QueryException $e) {
            self::assertSame(1062, $e->getCode());
        }

        self::assertFalse($db->getPDO()->inTransaction());
        self::assertSame(['one'], self::names($db));
    }

    #[DataProvider('connections')]
    public function testTransactionRollsBackWhenTheWorkReturnsAnError(string $class): void
    {
        $db = self::open($class);
        $ret = $db->transaction(static function (QuickPdo $db): CallReturn {
            $db->insert('result_rows', ['id' => 2, 'name' => 'two'])->orThrow();
            return $db->insert('result_rows', ['id' => 1, 'name' => 'again']);
        });

        self::assertTrue($ret->is_error());
        self::assertFalse($db->getPDO()->inTransaction());
        self::assertSame(['one'], self::names($db));
    }

    #[DataProvider('connections')]
    public function testAnInnerTransactionJoinsTheOpenOne(string $class): void
    {
        $db = self::open($class);
        try {
            $db->transaction(static function (QuickPdo $db): void {
                $db->transaction(static fn (QuickPdo $db) => $db->insert('result_rows', ['id' => 2, 'name' => 'two'])->orThrow());
                self::assertTrue($db->getPDO()->inTransaction());
                throw new RuntimeException('stop');
            });
        } catch (RuntimeException $e) {
            self::assertSame('stop', $e->getMessage());
        }

        self::assertSame(['one'], self::names($db));
    }

    #[DataProvider('connections')]
    public function testADeadlockIsRetriedAndOtherErrorsAreNot(string $class): void
    {
        $db = self::open($class);
        $deadlock = static fn () => new QueryException('Deadlock found', 1213, '40001');

        $runs = 0;
        self::assertSame('ok', $db->transaction(static function () use (&$runs, $deadlock): string {
            if (++$runs < 3) throw $deadlock();
            return 'ok';
        }));
        self::assertSame(3, $runs);

        foreach ([[$deadlock(), 3], [new QueryException('Duplicate', 1062, '23000'), 1], [new RuntimeException('x'), 1]] as [$error, $expected]) {
            $runs = 0;
            try {
                $db->transaction(static function () use (&$runs, $error): void {
                    $runs++;
                    throw $error;
                });
                self::fail('transaction() did not throw');
            } catch (RuntimeException $e) {
                self::assertSame($error, $e);
            }
            self::assertSame($expected, $runs);
            self::assertFalse($db->getPDO()->inTransaction());
        }
    }

    /** Two connections lock two rows in the opposite order, so the server itself ends one transaction. */
    public function testARealDeadlockIsReportedAsOne(): void
    {
        $db = self::open(EzSql::class);
        $db->insert('result_rows', ['id' => 2, 'name' => 'two'])->orThrow();
        $sql = 'UPDATE result_rows SET name = CONCAT(name, "!") WHERE id = ';
        $other = new \mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_DBNAME, (int)DB_PORT);
        // A heavier transaction on the other side, so the server picks this one to end.
        $other->query('CREATE TEMPORARY TABLE heavy (n INT) ENGINE=InnoDB');

        $runs = 0;
        $db->transaction(static function (QuickPdo $db) use (&$runs, $other, $sql): void {
            if (++$runs === 1) {
                $other->begin_transaction();
                $other->query('INSERT INTO result_rows VALUES (10,"a"),(11,"b"),(12,"c"),(13,"d"),(14,"e")');
                $other->query($sql.'2');
            }
            $db->quickQuery($sql.'1')->orThrow();
            if ($runs === 1) {
                $other->query($sql.'1', MYSQLI_ASYNC);
                usleep(300000);
            }
            try {
                $db->quickQuery($sql.'2')->orThrow();
            } catch (QueryException $e) {
                self::assertSame([1213, '40001'], [$e->getCode(), $e->getSqlState()]);
                $other->reap_async_query();
                $other->rollback();
                throw $e;
            }
        });

        self::assertSame(2, $runs);
        self::assertSame(['one!', 'two!'], self::names($db));
    }

    #[DataProvider('connections')]
    public function testUpdateToNullIsNotOverwrittenByAConditionValueOfTheSameName(string $class): void
    {
        $db = self::open($class);
        $db->update('result_rows', ['name' => null], 'name = :name1', ['name' => 'one'])->orThrow();

        self::assertSame([null], self::names($db));
    }
}
