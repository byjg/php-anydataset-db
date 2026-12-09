<?php

namespace ByJG\AnyDataset\Db;

use ByJG\AnyDataset\Core\Exception\DatabaseException;
use ByJG\AnyDataset\Core\Exception\NotAvailableException;
use ByJG\AnyDataset\Core\GenericIterator;
use ByJG\AnyDataset\Db\Exception\DbDriverNotConnected;
use ByJG\AnyDataset\Db\Interfaces\DbDriverInterface;
use ByJG\AnyDataset\Db\Interfaces\SqlDialectInterface;
use ByJG\AnyDataset\Db\Traits\DbCacheTrait;
use ByJG\AnyDataset\Db\Traits\TransactionTrait;
use ByJG\Serializer\PropertyHandler\PropertyHandlerInterface;
use ByJG\Util\Uri;
use ByJG\XmlUtil\Exception\FileException;
use ByJG\XmlUtil\Exception\XmlUtilException;
use Exception;
use InvalidArgumentException;
use Override;
use PDO;
use PDOStatement;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

abstract class DbPdoDriver implements DbDriverInterface
{
    use DbCacheTrait;
    use TransactionTrait;

    protected ?PDO $instance = null;

    protected bool $supportMultiRowset = false;

    const string DONT_PARSE_PARAM = "dont_parse_param";
    const string STRICT_PARAMS = "strict_params";
    const string UNIX_SOCKET = "unix_socket";

    /**
     * The URI keys read by AnyDataset itself. They are never sent to PDO in the DSN.
     */
    const array LIBRARY_KEYS = [self::DONT_PARSE_PARAM, self::STRICT_PARAMS];

    protected PdoObj $pdoObj;

    protected ?array $preOptions;

    protected ?array $postOptions;

    protected ?array $executeAfterConnect;

    /**
     * @var LoggerInterface
     */
    protected LoggerInterface $logger;

    /**
     * The URI with the driver's main scheme (the first of schema()) when it was given one of the
     * others: "postgres://" becomes "pgsql://", "mariadb://" becomes "mysql://". PdoObj takes the
     * PDO driver and the extension to check from the scheme, so an alias would ask for a
     * "pdo_postgres" that does not exist.
     */
    protected static function withMainScheme(Uri $connUri): Uri
    {
        $schemes = (array)static::schema();
        $scheme = strtolower($connUri->getScheme());
        if (empty($schemes) || $scheme === $schemes[0] || !in_array($scheme, $schemes, true)) {
            return $connUri;
        }

        $mainSchemeUri = $connUri->withScheme((string)$schemes[0]);
        assert($mainSchemeUri instanceof Uri);
        return $mainSchemeUri;
    }

    /**
     * DbPdoDriver constructor.
     *
     * @param Uri $connUri
     * @param array|null $preOptions
     * @param array|null $postOptions
     * @param array $executeAfterConnect
     * @throws DbDriverNotConnected|NotAvailableException
     */
    public function __construct(Uri $connUri, ?array $preOptions = null, ?array $postOptions = null, array $executeAfterConnect = [])
    {
        $this->logger = new NullLogger();
        $this->pdoObj = new PdoObj(static::withMainScheme($connUri));
        $this->preOptions = $preOptions;
        $this->postOptions = $postOptions;
        $this->executeAfterConnect = $executeAfterConnect;
        $this->reconnect();
    }

    /**
     * @throws DbDriverNotConnected
     */
    #[Override]
    public function reconnect(bool $force = false): bool
    {
        if ($this->isConnected() && !$force) {
            return false;
        }

        // Release old instance
        $this->disconnect();

        // Connect
        $this->instance = $this->pdoObj->createInstance($this->preOptions, $this->postOptions, $this->executeAfterConnect ?? []);

        return true;
    }

    #[Override]
    public function disconnect(): void
    {
        $this->instance = null;
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    /**
     *
     * @param string $sql
     * @param array|null $params
     * @param array|null &$cacheInfo
     * @return PDOStatement
     * @throws DbDriverNotConnected
     */
    #[Override]
    public function prepareStatement(string $sql, ?array $params = null, ?array &$cacheInfo = []): PDOStatement
    {
        if (is_null($this->getInstance())) {
            throw new RuntimeException('Database connection is not established');
        }

        if (!$this->getUri()->hasQueryKey(self::DONT_PARSE_PARAM)) {
            list($sql, $params) = ParameterBinder::prepareParameterBindings(
                $this->pdoObj->getUri(),
                $sql,
                $params,
                $this->getUri()->hasQueryKey(self::STRICT_PARAMS)
            );
        }

        if (($cacheInfo['sql'] ?? "") != $sql || empty($cacheInfo['stmt'])) {
            $stmt = $this->getInstance()->prepare($sql);
        } else {
            $stmt = $cacheInfo['stmt'];
        }

        if (!empty($params)) {
            foreach ($params as $key => $value) {
                // Bound as a string, false would be '', which boolean and integer columns reject.
                // Not PDO::PARAM_BOOL: pgsql renders it 't'/'f', which an integer column rejects.
                $stmt->bindValue(
                    ":" . ParameterBinder::sanitizeParameterKey($key),
                    is_bool($value) ? (int)$value : $value
                );
            }
        }

        $this->logger->debug("SQL: $sql\nParams: " . (json_encode($params ?? []) ?: '[]'));

        $cacheInfo['sql'] = $sql;
        $cacheInfo['stmt'] = $stmt;

        return $stmt;
    }

    #[Override]
    public function executeCursor(mixed $statement): void
    {
        if (!($statement instanceof PDOStatement)) {
            throw new InvalidArgumentException("The statement parameter must be a PDOStatement object");
        }

        $statement->execute();
    }

    #[Override]
    public function processMultiRowset(mixed $statement): void
    {
        if (!($statement instanceof PDOStatement)) {
            throw new InvalidArgumentException("The statement parameter must be a PDOStatement object");
        }

        if ($this->isSupportMultiRowset()) {
            // Advance through rowsets to surface any errors from later statements
            // This loop intentionally does nothing but advance - any errors will be thrown automatically
            while ($statement->nextRowset()) {
                // Intentionally empty - just consuming rowsets to trigger any errors
            }
        }
    }

    /**
     * Handles PDOStatement specific statement type
     *
     * @param mixed $statement The statement to check and handle
     * @param string|null $entityClass Optional entity class name to return rows as objects
     * @param PropertyHandlerInterface|null $entityTransformer Optional transformation function for customizing entity mapping
     * @return GenericDbIterator|GenericIterator Returns GenericIterator for the statement
     */
    #[Override]
    public function getDriverIterator(mixed $statement, ?string $entityClass = null, ?PropertyHandlerInterface $entityTransformer = null): GenericDbIterator|GenericIterator
    {
        if ($statement instanceof PDOStatement) {
            return new DbIterator($statement, $entityClass, $entityTransformer);
        }

        throw new InvalidArgumentException('The argument needs to be a PDOStatement object');
    }

    #[Override]
    public function getStatementFields(mixed $statement): array
    {
        if (!($statement instanceof PDOStatement)) {
            throw new InvalidArgumentException('The argument needs to be a PDOStatement object');
        }

        $fields = [];
        $columnCount = $statement->columnCount();
        for ($i = 0; $i < $columnCount; $i++) {
            $meta = $statement->getColumnMeta($i);
            $fields[] = strtolower($meta['name']);
        }
        return $fields;
    }

    /**
     *
     * @return PDO|null
     */
    #[Override]
    public function getDbConnection(): ?PDO
    {
        return $this->instance;
    }

    protected ?SqlDialectInterface $sqlDialect = null;

    #[Override]
    public function getSqlDialect(): SqlDialectInterface
    {
        if (empty($this->sqlDialect)) {
            $helperClass = $this->getSqlDialectClass();
            $this->sqlDialect = new $helperClass();
        }
        return $this->sqlDialect;
    }

    #[Override]
    public function getUri(): Uri
    {
        return $this->pdoObj->getUri();
    }

    /**
     * @return bool
     */
    #[Override]
    public function isSupportMultiRowset(): bool
    {
        return $this->supportMultiRowset;
    }

    /**
     * @param bool $multipleRowSet
     */
    #[Override]
    public function setSupportMultiRowset(bool $multipleRowSet): void
    {
        $this->supportMultiRowset = $multipleRowSet;
    }


    /**
     * @throws DbDriverNotConnected
     */
    #[Override]
    public function isConnected(bool $softCheck = false, bool $throwError = false): bool
    {
        if (empty($this->instance)) {
            if ($throwError) {
                throw new DbDriverNotConnected('DbDriver not connected');
            }
            return false;
        }

        if ($softCheck) {
            return true;
        }

        try {
            $this->instance->query($this->getSqlDialect()->getPingSql()); // Do not use $this->getInstance()
        } catch (Exception $ex) {
            if ($throwError) {
                throw new DbDriverNotConnected('DbDriver not connected');
            }
            return false;
        }

        return true;
    }

    /**
     * @throws DbDriverNotConnected
     */
    protected function getInstance(): PDO
    {
        $this->isConnected(true, true);
        if ($this->instance === null) {
            throw new DbDriverNotConnected('PDO instance is null');
        }
        return $this->instance;
    }

    #[Override]
    public function enableLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    #[Override]
    public function log(string $message, array $context = []): void
    {
        $this->logger->debug($message, $context);
    }

    /**
     * @throws DbDriverNotConnected
     */
    protected function transactionHandler(TransactionStageEnum $action, string $isoLevelCommand = ""): void
    {
        $instance = $this->getInstance();

        switch ($action) {
            case TransactionStageEnum::Begin:
                if (!empty($isoLevelCommand)) {
                    $instance->exec($isoLevelCommand);
                }
                $instance->beginTransaction();
                break;
            case TransactionStageEnum::Commit:
                $instance->commit();
                break;
            case TransactionStageEnum::Rollback:
                $instance->rollBack();
                break;
        }
    }
}
