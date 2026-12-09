<?php

namespace ByJG\AnyDataset\Db;

use ByJG\AnyDataset\Core\Exception\NotAvailableException;
use ByJG\AnyDataset\Db\Exception\DbDriverNotConnected;
use ByJG\AnyDataset\Db\SqlDialect\DblibDialect;
use ByJG\Util\Uri;
use Override;

class PdoDblib extends PdoPdo
{
    #[Override]
    public static function schema(): array
    {
        return ['dblib'];
    }

    #[Override]
    public function getSqlDialectClass(): string
    {
        return DblibDialect::class;
    }


    /**
     * PdoDblib constructor.
     *
     * @param Uri $connUri
     * @throws DbDriverNotConnected
     * @throws NotAvailableException
     */
    public function __construct(Uri $connUri)
    {
        $this->setSupportMultiRowset(true);

        // Run after instance is created
        // Solve the error:
        // SQLSTATE[HY000]: General error: 1934 General SQL Server error: Check messages from the SQL Server [1934]
        // (severity 16) [(null)]
        //
        // http://gullele.wordpress.com/2010/12/15/accessing-xml-column-of-sql-server-from-php-pdo/
        // http://stackoverflow.com/questions/5499128/error-when-using-xml-in-stored-procedure-pdo-ms-sql-2008
        $executeAfterConnect = [
            'SET QUOTED_IDENTIFIER ON',
            'SET ANSI_WARNINGS ON',
            'SET ANSI_PADDING ON',
            'SET ANSI_NULLS ON',
            'SET CONCAT_NULL_YIELDS_NULL ON',
        ];

        // getMssqlUri() builds a new URI: keep the library keys (dont_parse_param, strict_params) the user set.
        $mssqlUri = $this->getMssqlUri($connUri);
        foreach (DbPdoDriver::LIBRARY_KEYS as $key) {
            if ($connUri->hasQueryKey($key)) {
                $mssqlUri = $mssqlUri->withQueryKeyValue($key, (string)$connUri->getQueryPart($key));
            }
        }

        parent::__construct($mssqlUri, [], [], $executeAfterConnect);
    }

    protected function getMssqlUri(Uri $connUri): Uri
    {
        $uri = Uri::getInstance("dblib://");

        return $uri
            ->withUserInfo($connUri->getUsername() ?? '', $connUri->getPassword())
            ->withHost($connUri->getScheme())
            ->withQueryKeyValue("host", $connUri->getHost() . (!empty($connUri->getPort()) ? "," . strval($connUri->getPort()) : ""))
            ->withQueryKeyValue("dbname", ltrim($connUri->getPath(), "/"))
        ;
    }
}
