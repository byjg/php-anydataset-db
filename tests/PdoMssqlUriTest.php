<?php

namespace Tests;

use ByJG\AnyDataset\Db\DbPdoDriver;
use ByJG\AnyDataset\Db\PdoDblib;
use ByJG\AnyDataset\Db\PdoSqlsrv;
use ByJG\Util\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The SQL Server drivers build a new "pdo://" URI from the one the user gives. The library keys
 * (dont_parse_param, strict_params) must survive it, and must still be kept out of the PDO DSN.
 * reconnect() is replaced so no database (and no pdo_dblib/pdo_sqlsrv) is needed.
 */
class PdoMssqlUriTest extends TestCase
{
    public static function providerDrivers(): array
    {
        return [
            'dblib' => [PdoDblib::class, 'dblib'],
            'sqlsrv' => [PdoSqlsrv::class, 'sqlsrv'],
        ];
    }

    private function createDriver(string $class, Uri $uri): DbPdoDriver
    {
        $driver = $class === PdoDblib::class
            ? new class($uri) extends PdoDblib {
                #[\Override]
                public function reconnect(bool $force = false): bool
                {
                    return false;
                }

                public function getConnStr(): string
                {
                    return $this->pdoObj->getConnStr();
                }
            }
            : new class($uri) extends PdoSqlsrv {
                #[\Override]
                public function reconnect(bool $force = false): bool
                {
                    return false;
                }

                public function getConnStr(): string
                {
                    return $this->pdoObj->getConnStr();
                }
            };

        return $driver;
    }

    #[DataProvider('providerDrivers')]
    public function testLibraryKeysAreKept(string $class, string $scheme): void
    {
        $uri = new Uri("$scheme://sa:pass@db.local:1433/tempdb?"
            . DbPdoDriver::DONT_PARSE_PARAM . "=&" . DbPdoDriver::STRICT_PARAMS . "=1");

        $driver = $this->createDriver($class, $uri);

        $this->assertTrue($driver->getUri()->hasQueryKey(DbPdoDriver::DONT_PARSE_PARAM));
        $this->assertTrue($driver->getUri()->hasQueryKey(DbPdoDriver::STRICT_PARAMS));
        $this->assertSame('1', $driver->getUri()->getQueryPart(DbPdoDriver::STRICT_PARAMS));
    }

    #[DataProvider('providerDrivers')]
    public function testLibraryKeysAreNotInTheDsn(string $class, string $scheme): void
    {
        $plain = $this->createDriver($class, new Uri("$scheme://sa:pass@db.local:1433/tempdb"));
        $withKeys = $this->createDriver($class, new Uri("$scheme://sa:pass@db.local:1433/tempdb?"
            . DbPdoDriver::DONT_PARSE_PARAM . "=&" . DbPdoDriver::STRICT_PARAMS . "=1"));

        $this->assertFalse($plain->getUri()->hasQueryKey(DbPdoDriver::DONT_PARSE_PARAM));
        $this->assertFalse($plain->getUri()->hasQueryKey(DbPdoDriver::STRICT_PARAMS));
        $this->assertStringContainsString('db.local,1433', $withKeys->getConnStr());
        $this->assertSame($plain->getConnStr(), $withKeys->getConnStr());
    }
}
