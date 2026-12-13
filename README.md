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

As with ezSQL on mysqli: values come back as strings, SQL is sent as written, and errors throw
`mysqli_sql_exception` when mysqli reports errors strictly (the PHP 8.1+ default). Set `$db->throw_errors = false`
to get ezSQL's quiet mode (methods return `false` and record `last_error`). To keep the old class name, alias or
extend it: `class ezSQL_mysqli extends \ThreeDevs\QuickPdo\EzSql {}`.

PHP version 7.4

@category    library\
@package     three_devs/call_return\
@author      Tanmay Chakrabarty <tanmay@3-devs.com>\
@owner       3DEVs IT LTD <info@3-devs.com>\
@access      public\
@version     2.0.0\
@license     https://www.apache.org/licenses/LICENSE-2.0.html  
@link        https://github.com/3DEVS-IT-LTD/quick-pdo  
