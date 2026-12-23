![Packagist PHP Version Support](https://img.shields.io/packagist/php-v/three_devs/quick_pdo?style=flat-square)  
# Quick PDO

An easy to implement and use PDO wrapper for PHP 7.4 and up. 

Quick PDO, as its name implies, is a PDO wrapper for PHP 7.4+ to let users use different PDO features for database query operations in an elegant and easy way. 

We wrote this wrapper so that we can eliminate a lot of repeated code

This class is developed and offered by 3-devs IT Ltd.\
https://3-devs.com

Install the package using composer\
```composer require three_devs/quick_pdo```

## EzSql: ezSQL on PDO

`ThreeDevs\QuickPdo\EzSql` is a drop-in replacement for `ezSQL_mysqli` (ezSQL 2.17). It keeps ezSQL's methods
(`get_var`, `get_row`, `get_results`, `get_col`, `query`, `insert_update`, `escape`, ...), properties and return
values, so existing code keeps working while the connection underneath is PDO.

```php
$db = new \ThreeDevs\QuickPdo\EzSql($user, $password, $database, 'localhost:3306', 'utf8mb4');
$row = $db->get_row("SELECT * FROM users WHERE id = 1");          // ['id' => '1', ...]
$db->default_return = \ThreeDevs\QuickPdo\EzSql::OBJECT;           // rows as objects by default
```

As with ezSQL on mysqli, values come back as strings and SQL is sent as written. SQL and connection errors throw
`ThreeDevs\QuickPdo\QueryException` (see v5.0 below). Set `$db->throw_errors = false` to get ezSQL's quiet mode
(methods return `false` and record `last_error`). To keep the old class name, extend it:
`class ezSQL_mysqli extends \ThreeDevs\QuickPdo\EzSql {}`.

### Bound parameters (v3.3)

For new and changed code, pass values as `$params` instead of escaping them into the SQL. `get_var`, `get_row`,
`get_col`, `get_results`, `get_pluck`, `query_insert_replace` and `query_update_delete` take it as their last
argument; use a named argument so the earlier ones keep their defaults:

```php
$row  = $db->get_row("SELECT * FROM users WHERE email = :email", params: ['email' => $email]);
$rows = $db->get_results("SELECT * FROM users WHERE status = ? ORDER BY id LIMIT ?", 'id', params: [$status, 20]);
$ret  = $db->query_update_delete("UPDATE users SET name = :name WHERE id = :id", ['name' => $name, 'id' => (int)$id]);
```

- Named (`:name`, keys with or without the colon) or positional (`?`, a list). Not both in one query.
- An `int` is sent unquoted, so `LIMIT ?` needs an int: cast values that come from a request. A `bool` is sent as
  1 or 0, `null` as NULL, anything else as a quoted string. Arrays are refused: build `IN (?, ?, ...)` yourself.
- Values are quoted by PDO for the connection's charset, as `escape()` does, and the query still runs as one
  text statement, so results are exactly what the escaped version returns.
- `last_query` and the error log keep the SQL with its placeholders, not the values.
- Without `$params` nothing changes: placeholders are not parsed and the query goes through `query()`, so
  subclasses that override `query()` still see it. A query with `$params` does not go through `query()`.
- A wrong number of values, or an unknown name, is an error like a SQL error (SQLSTATE HY093).

### Bound values in SQL built as a string (v3.4)

Code that builds SQL in pieces (conditions in helpers, sub-queries, a count query that reuses a condition) can
bind its values with `EzSql::param()` where it used to write a quoted, escaped value. Write the placeholder it
returns without quotes:

```php
$condition = " AND name = '".$db->escape($name)."'";                // before
$condition = " AND name = ".EzSql::param($name);                    // after
$condition = " AND id IN (".EzSql::param_list($ids).")";            // for IN ('a','b',...)
$rows = $db->get_results("SELECT * FROM users WHERE 1".$condition);
```

- The value is kept until a query containing its placeholder runs, on any `EzSql` in the process, and is then
  bound. MySQL receives exactly what the quoted, escaped value sent: values are sent as strings (`null` and
  `false` as `''`, `true` as `'1'`), and an empty `param_list()` is one `''`.
- The same SQL can run more than once. The process keeps up to 100,000 values, dropping those least recently
  created or used, so a long job can reuse its conditions. SQL whose values were dropped, or that was built in
  another request, fails with a `LogicException` instead of running with a wrong value.
- A placeholder written inside quotes (`'".EzSql::param($x)."'`) throws a `LogicException`. Placeholder names
  include a random part, so text that someone typed can never match one.
- `last_query` and the error log show the placeholders, not the values. To show or check SQL with its values
  (debug output, tests), use `EzSql::interpolate($sql)`; run the SQL itself, not that.

### EzSql is a QuickPdo (v4.0)

`EzSql` extends `QuickPdo`, so QuickPdo's methods work on an ezSQL connection, on the same connection and so
inside the same transactions:

```php
$names = $db->selectKeyPair("SELECT id, name FROM users WHERE status = :status", ['status' => 'active'])->get_data();
$db->insert('users', ['name' => $name]);                           // a CallReturn, as with QuickPdo
$pdo = $db->getPDO();                                              // the same PDO as $db->dbh
```

- QuickPdo's methods keep QuickPdo's behaviour: they return a `CallReturn`, and an SQL error is a `CallReturn`
  error, not an exception (see `orThrow()` below). They use the connection's ezSQL flags, so values come back as strings.
- The connection opens on first use, as with ezSQL; `closeConnection()` is `disconnect()`.
- `query()` is ezSQL's. QuickPdo's `query()` is `quickQuery()`, or `query()` given a `QUERY_RETURN_*` mode.
- QuickPdo's connection flags come from `connectionOptions()`: a subclass adds or changes them with
  `array_replace(parent::connectionOptions(), [...])`. EzSql turns on emulated prepares and string values and
  turns off multi-statements this way.
- **Upgrading from 3.x:** a subclass of `EzSql` that overrides `query()` must accept QuickPdo's three
  parameters: `public function query($sql, $params = [], $query_return = null)`, and pass them on to
  `parent::query()`. A subclass of `QuickPdo` that overrides `query()` no longer sees the `select*()` queries,
  which now run through `quickQuery()`.

### QueryException, no mysqli (v5.0)

EzSql's SQL and connection errors throw `ThreeDevs\QuickPdo\QueryException`. It carries what native mysqli
reported: `getCode()` is the server's error number (`1062` for a duplicate key), `getMessage()` its message and
`getSqlState()` the SQLSTATE. It extends `PDOException`, and `getPrevious()` is the original `PDOException`.

```php
try {
    $db->query("INSERT INTO users (email) VALUES ('a@example.com')");
} catch (\ThreeDevs\QuickPdo\QueryException $e) {
    if ($e->getCode() === 1062) { /* already there */ }
}
```

**Upgrading from 4.x:**
- Catch `QueryException` (or `PDOException`) where you caught `mysqli_sql_exception`.
- `$throw_errors` is `true` by default and no longer follows `mysqli_report()`. Set it to `false` for the quiet mode.
- The package no longer uses ext-mysqli.

### orThrow() and transaction() (v5.1)

QuickPdo's query methods still return a `CallReturn` (now its subclass `QueryResult`). Where the code must not go on
after a failed query, add `orThrow()`: it throws the `QueryException`, or returns the same result after a success.

```php
$user = $db->selectObject("SELECT * FROM users WHERE id = :id", ['id' => $id], true)->orThrow()->get_data();

$ret = $db->insert('users', ['email' => $email]);
if ($ret->is_error() && $ret->getException()->getCode() === 1062) { /* already there */ }
```

`transaction()` commits when the callback returns, and rolls back when it throws or returns a `CallReturn` error:

```php
$orderId = $db->transaction(function ($db) use ($order, $items) {
    $id = $db->insert('orders', $order)->orThrow()->get_data();
    foreach ($items as $item) $db->insert('order_items', ['order_id' => $id] + $item)->orThrow();
    return $id;
});
```

- A failed query does not throw by itself inside `transaction()`. Use `orThrow()` on each one.
- Inside an open transaction the callback joins it; the outer one commits or rolls back.
- When a deadlock is thrown the callback runs again, three times in all by default, so keep emails and other side
  effects outside it.
- Fixed: `update()` with a column set to `null` and a condition value of the same name wrote the condition's value to
  the column. The condition value is now renamed, as for any other duplicate name (`name` becomes `:name1`).

### fetch*() and execute() (v5.2)

Short forms of the select methods that throw a `QueryException` when the query fails and return the data itself.
Rows are objects.

```php
$users = $db->fetchObjects("SELECT * FROM users WHERE status = :status", ['status' => 'active']); // [] when none
$user  = $db->fetchObject("SELECT * FROM users WHERE id = :id", ['id' => $id]);                   // null when none
$total = $db->fetchValue("SELECT COUNT(*) FROM users");                                           // null when no row
$names = $db->fetchColumn("SELECT name FROM users");
$byId  = $db->fetchPairs("SELECT id, name FROM users");
$users = $db->fetchObjectsBy("SELECT * FROM users", 'id');                                             // keyed by id (v5.3)
$rows  = $db->execute("UPDATE users SET status = 'old' WHERE seen < :day", ['day' => $day]);      // changed rows
```

- Every value is sent as a string, as in the other QuickPdo methods, so `LIMIT :n` does not work: write
  `LIMIT ".(int)$n`.
- `fetchValue()` returns an empty string as an empty string. EzSql's `get_var()` turns it into `null`.
- On an `EzSql`, all of QuickPdo's methods now accept SQL built with `EzSql::param()` and `param_list()`, also in the
  condition of `update()` and `delete()`.
- `insert()`, `insert_multiple()` and `update()` take plain column names only (letters, digits, `_`) and throw an
  `InvalidArgumentException` for anything else, so array keys from a request cannot become SQL. `update()` quotes the
  names, so reserved words such as `order` work.
- An array as a value throws an `InvalidArgumentException`. PDO used to save the word `Array`.
- `fetchObjectsBy()` (v5.3) keys the rows by a column, like the second argument of EzSql's `get_results()`. A later row
  with the same value replaces an earlier one; a column that the rows do not have throws an `InvalidArgumentException`.
- Since v5.3 an `EzSql` also counts QuickPdo's queries in `$num_queries` and keeps them in `$all_queries` while
  `$record_queries` is on. A subclass of `QuickPdo` can override `before_query($sql)` for the same purpose.

PHP version 7.4

@category    library\
@package     three_devs/call_return\
@author      Tanmay Chakrabarty <tanmay@3-devs.com>\
@owner       3DEVs IT LTD <info@3-devs.com>\
@access      public\
@version     2.0.0\
@license     https://www.apache.org/licenses/LICENSE-2.0.html  
@link        https://github.com/3DEVS-IT-LTD/quick-pdo  
