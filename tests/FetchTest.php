<?php

namespace ThreeDevs\QuickPdoIntegrationTests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreeDevs\QuickPdo\EzSql;
use ThreeDevs\QuickPdo\QueryException;
use ThreeDevs\QuickPdo\QuickPdo;

/** v5.2: fetch*() and execute(), param() in QuickPdo's methods, safe column names. Needs DB_DBNAME, a disposable database. */
class FetchTest extends TestCase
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
        $db->getPDO()->exec('DROP TABLE IF EXISTS fetch_rows');
        $db->getPDO()->exec('CREATE TABLE fetch_rows (id INT PRIMARY KEY, name VARCHAR(50) NULL, `order` INT NULL) ENGINE=InnoDB');
        $db->getPDO()->exec("INSERT INTO fetch_rows VALUES (1, 'one', 10), (2, 'O\\'Brien', 20), (3, NULL, NULL), (4, '', 40)");
        return $db;
    }

    #[DataProvider('connections')]
    public function testFetchObjects(string $class): void
    {
        $db = self::open($class);
        $rows = $db->fetchObjects('SELECT id, name FROM fetch_rows WHERE id < :max ORDER BY id', ['max' => 3]);

        self::assertCount(2, $rows);
        self::assertIsObject($rows[0]);
        self::assertSame(['one', "O'Brien"], [$rows[0]->name, $rows[1]->name]);
        self::assertSame([], $db->fetchObjects('SELECT * FROM fetch_rows WHERE id = :id', ['id' => 99]));
    }

    #[DataProvider('connections')]
    public function testFetchObject(string $class): void
    {
        $db = self::open($class);
        self::assertSame('one', $db->fetchObject('SELECT * FROM fetch_rows WHERE id = :id', ['id' => 1])->name);
        self::assertNull($db->fetchObject('SELECT * FROM fetch_rows WHERE id = :id', ['id' => 99]));
    }

    #[DataProvider('connections')]
    public function testFetchValueTellsNoRowNullAndEmptyApart(string $class): void
    {
        $db = self::open($class);
        self::assertEquals(4, $db->fetchValue('SELECT COUNT(*) FROM fetch_rows'));
        self::assertEquals(0, $db->fetchValue('SELECT COUNT(*) FROM fetch_rows WHERE id > 99'));
        self::assertSame('', $db->fetchValue('SELECT name FROM fetch_rows WHERE id = 4'));
        self::assertNull($db->fetchValue('SELECT name FROM fetch_rows WHERE id = 3'));
        self::assertNull($db->fetchValue('SELECT name FROM fetch_rows WHERE id = 99'));
    }

    #[DataProvider('connections')]
    public function testFetchColumnAndPairs(string $class): void
    {
        $db = self::open($class);
        self::assertSame(['one', "O'Brien", null, ''], $db->fetchColumn('SELECT name FROM fetch_rows ORDER BY id'));
        self::assertSame([], $db->fetchColumn('SELECT name FROM fetch_rows WHERE id = 99'));
        self::assertSame([1 => 'one', 2 => "O'Brien"], $db->fetchPairs('SELECT id, name FROM fetch_rows WHERE id < 3 ORDER BY id'));
        self::assertSame([], $db->fetchPairs('SELECT id, name FROM fetch_rows WHERE id = 99'));
    }

    #[DataProvider('connections')]
    public function testExecuteReturnsTheNumberOfChangedRows(string $class): void
    {
        $db = self::open($class);
        self::assertSame(2, $db->execute('UPDATE fetch_rows SET name = :name WHERE id > :id', ['name' => 'x', 'id' => 2]));
        self::assertSame(0, $db->execute('DELETE FROM fetch_rows WHERE id = :id', ['id' => 99]));
    }

    #[DataProvider('connections')]
    public function testEveryFetchMethodThrowsWhenTheQueryFails(string $class): void
    {
        $db = self::open($class);
        foreach (['fetchObjects', 'fetchObject', 'fetchValue', 'fetchColumn', 'fetchPairs', 'execute'] as $method) {
            try {
                $db->$method('SELECT * FROM fetch_missing');
                self::fail("$method() did not throw");
            } catch (QueryException $e) {
                self::assertSame(1146, $e->getCode(), $method);
            }
        }
    }

    #[DataProvider('connections')]
    public function testAValueNeverBecomesSql(string $class): void
    {
        $db = self::open($class);
        foreach (["' OR '1'='1", "x' UNION SELECT 1,2,3 -- ", '\\', "1; DROP TABLE fetch_rows"] as $attack) {
            self::assertSame([], $db->fetchObjects('SELECT * FROM fetch_rows WHERE name = :name', ['name' => $attack]), $attack);
        }
        self::assertCount(4, $db->fetchObjects('SELECT * FROM fetch_rows'));
    }

    public function testParamWorksInEveryQuickPdoMethodOfAnEzSql(): void
    {
        $db = self::open(EzSql::class);
        $condition = 'name = '.EzSql::param("O'Brien").' AND id IN ('.EzSql::param_list([1, 2]).')';

        self::assertSame('2', $db->fetchObject("SELECT id FROM fetch_rows WHERE $condition")->id);
        self::assertSame('1', $db->fetchValue("SELECT COUNT(*) FROM fetch_rows WHERE $condition AND id > :min", ['min' => 1]));
        self::assertSame('2', $db->selectAssoc("SELECT id FROM fetch_rows WHERE $condition")->orThrow()->get_data()[0]['id']);
        self::assertSame(1, $db->update('fetch_rows', ['name' => 'new'], $condition)->orThrow()->get_data());
        self::assertSame(1, $db->delete('fetch_rows', 'name = '.EzSql::param('new'))->orThrow()->get_data());
        self::assertSame('3', $db->fetchValue('SELECT COUNT(*) FROM fetch_rows'));
    }

    public function testAQuotedParamIsRefusedInQuickPdoMethodsToo(): void
    {
        $db = self::open(EzSql::class);
        $this->expectException(\LogicException::class);
        $db->fetchObjects("SELECT * FROM fetch_rows WHERE name = '".EzSql::param('one')."'");
    }

    #[DataProvider('connections')]
    public function testUpdateAcceptsAColumnThatIsAReservedWord(string $class): void
    {
        $db = self::open($class);
        self::assertSame(1, $db->update('fetch_rows', ['order' => 5], 'id = :id', ['id' => 1])->orThrow()->get_data());
        self::assertEquals(5, $db->fetchValue('SELECT `order` FROM fetch_rows WHERE id = 1'));
    }

    #[DataProvider('connections')]
    public function testAColumnNameNeverBecomesSql(string $class): void
    {
        $db = self::open($class);
        $calls = [
            'insert' => fn (string $column) => $db->insert('fetch_rows', ['id' => 9, $column => 'x']),
            'insert_multiple' => fn (string $column) => $db->insert_multiple('fetch_rows', [['id' => 9, $column => 'x']]),
            'update' => fn (string $column) => $db->update('fetch_rows', [$column => 'x'], 'id = 1'),
        ];
        foreach ($calls as $method => $call) {
            foreach (['name` = (SELECT 1), `name', 'name = 1, name', 'a.name', "name\n", ''] as $column) {
                try {
                    $call($column);
                    self::fail("$method() took the column $column");
                } catch (InvalidArgumentException $e) {
                    self::assertStringStartsWith('Not a column name', $e->getMessage());
                }
            }
        }
        self::assertEquals(4, $db->fetchValue('SELECT COUNT(*) FROM fetch_rows'));
    }

    #[DataProvider('connections')]
    public function testAnArrayValueIsRefusedInsteadOfSavedAsTheWordArray(string $class): void
    {
        $db = self::open($class);
        $this->expectException(InvalidArgumentException::class);
        $db->insert('fetch_rows', ['id' => 9, 'name' => ['a', 'b']]);
    }

    #[DataProvider('connections')]
    public function testInsertMultipleStillInserts(string $class): void
    {
        $db = self::open($class);
        $ret = $db->insert_multiple('fetch_rows', [['id' => 7, 'name' => "a'b"], ['id' => 8, 'name' => null]])->orThrow()->get_data();
        self::assertSame(2, $ret['inserted_rows']);
        self::assertSame(["a'b", null], $db->fetchColumn('SELECT name FROM fetch_rows WHERE id > 6 ORDER BY id'));
    }
}