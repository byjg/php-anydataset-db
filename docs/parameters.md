---
sidebar_position: 14
---

# Passing Parameters to PDODriver

You can pass parameters directly to the PDODriver by adding query parameters to the connection string.

## Using PDO Constants

```php
<?php
use ByJG\Util\Uri;
use ByJG\AnyDataset\Db\Factory;
use PDO;

$uri = Uri::getInstance("mysql://root:password@localhost")
    ->withQueryKeyValue(PDO::MYSQL_ATTR_COMPRESS, 1);
$db = Factory::getDbInstance($uri);
```

## Special Parameters

AnyDatasetDB has some special parameters defined in the `DbPdoDriver` class:

| Parameter                       | Value     | Description                                                                                                        |
|---------------------------------|-----------|--------------------------------------------------------------------------------------------------------------------|
| `DbPdoDriver::DONT_PARSE_PARAM` | any value | If this parameter is set with any value, AnyDataset won't parse the SQL to find the values to bind the parameters. |
| `DbPdoDriver::UNIX_SOCKET`      | path      | PDO will use "unix_socket=" instead of "host=" for the connection.                                                 |
| `DbPdoDriver::STRICT_PARAMS`    | any value | A named placeholder without a value throws `InvalidArgumentException` instead of becoming `null`.                 |

`STRICT_PARAMS` is also read by the OCI8 (`oci8://`) and Cloudflare D1 (`d1://`) drivers, and
`DONT_PARSE_PARAM` by Cloudflare D1. The OCI8 driver does not read `DONT_PARSE_PARAM`: it always parses the
parameters. `DONT_PARSE_PARAM` and `STRICT_PARAMS` are never sent to PDO in the DSN.

### Example: Skipping SQL parameter parsing

```php
<?php
use ByJG\Util\Uri;
use ByJG\AnyDataset\Db\DbPdoDriver;
use ByJG\AnyDataset\Db\Factory;

$uri = Uri::getInstance("sqlite:///path/to/database.db")
    ->withQueryKeyValue(DbPdoDriver::DONT_PARSE_PARAM, "");

$db = Factory::getDbInstance($uri);
```

### Example: Throwing on a missing parameter

By default a named placeholder without a value is replaced by `null`, so `WHERE id = :id` with no `id`
matches nothing. With `STRICT_PARAMS` it throws instead, naming the missing placeholder(s):

```php
<?php
use ByJG\Util\Uri;
use ByJG\AnyDataset\Db\DatabaseExecutor;
use ByJG\AnyDataset\Db\DbPdoDriver;
use ByJG\AnyDataset\Db\Factory;

$uri = Uri::getInstance("sqlite:///path/to/database.db")
    ->withQueryKeyValue(DbPdoDriver::STRICT_PARAMS, "1");

$executor = DatabaseExecutor::using(Factory::getDbInstance($uri));

// InvalidArgumentException: Missing value for the parameter(s): :id
$executor->getIterator("SELECT * FROM users WHERE id = :id", []);
```

`DONT_PARSE_PARAM` skips this check, as it skips all parameter parsing.

### Example: Using UNIX Socket

```php
<?php
use ByJG\Util\Uri;
use ByJG\AnyDataset\Db\DbPdoDriver;
use ByJG\AnyDataset\Db\Factory;

// Note: there are 3 slashes after the protocol
// The first one is the separator between the protocol and the host
$uri = Uri::getInstance("mysql:///" . $dbname)
    ->withQueryKeyValue(DbPdoDriver::UNIX_SOCKET, "/run/mysql.sock");

$db = Factory::getDbInstance($uri);
```

## Advanced Constructor Options

The constructors of the specific drivers (`PdoMysql`, `PdoPgsql`, ...) take only the `Uri` and set their own
options. `PdoPdo` (see [Generic PDO Driver](generic-pdo-driver.md)) and `PdoLiteral` (see
[Literal PDO Connection String](literal-pdo-driver.md)) accept additional options:

```php
<?php
use ByJG\AnyDataset\Db\PdoLiteral;

// Pre-connection options (applied before connection)
$preOptions = [PDO::ATTR_PERSISTENT => true];

// Post-connection options (applied after connection)
$postOptions = [PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true];

// SQL commands to execute after connection
$executeAfterConnect = ["SET NAMES 'utf8'", "SET time_zone = '+00:00'"];

$db = new PdoLiteral(
    "mysql:host=hostname;dbname=database",
    "username",
    "password",
    $preOptions,
    $postOptions,
    $executeAfterConnect
);
```
