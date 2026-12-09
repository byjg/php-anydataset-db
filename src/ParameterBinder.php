<?php

namespace ByJG\AnyDataset\Db;

use ByJG\Util\Uri;
use InvalidArgumentException;

/**
 * Utility class to bind and process SQL parameters
 *
 * Handles parameter placeholder replacement and parameter binding
 * for different database drivers.
 */
class ParameterBinder
{

    /**
     * Get the parameter placeholder pattern for the current connection
     *
     * Each database provider has its own model for passing parameters.
     * This method defines how each provider names and defines parameters.
     *
     * The default pattern is ":_"
     * The symbol "_" will be replaced by the parameter name
     *
     * @param Uri $connData Connection URI containing configuration
     * @return string The parameter placeholder pattern
     */
    public static function getParameterPlaceholderPattern(Uri $connData): string
    {
        return $connData->getQueryPart("parammodel") ?? ":_";
    }

    /**
     * Prepare parameter bindings for SQL execution
     *
     * Transforms generic parameters (e.g., :param) into parameters recognized
     * by the specific database provider, based on the connection configuration.
     *
     * @param Uri $connData Connection URI containing configuration
     * @param string $sql The SQL query with parameter placeholders
     * @param array|null $params The parameters to bind
     * @param bool $strict Throw when a placeholder has no value, instead of replacing it by null
     * @return array An array with [adjusted SQL, used parameters]
     * @throws InvalidArgumentException
     */
    public static function prepareParameterBindings(Uri $connData, string $sql, ?array $params = null, bool $strict = false): array
    {
        $paramSubstName = self::getParameterPlaceholderPattern($connData);

        $sqlAlter = preg_replace("~'.*?((\\\\'|'').*?)*'~", "", $sql);
        preg_match_all(
            "/(?<!:):(?<param>[_\\w\\d]+)\b/",
            $sqlAlter ?? $sql,
            $matches
        );

        $usedParams = [];
        $missingParams = [];
        $params = self::normalizeParameterKeys($params);

        foreach ($matches['param'] as $paramName) {
            if (!array_key_exists($paramName, $params)) {
                $missingParams[] = $paramName;
                // Remove NON DEFINED parameters
                $replaced = preg_replace(
                    [
                        "/(?<!:):$paramName\b/"
                    ],
                    [
                        "null"
                    ],
                    $sql
                );
                $sql = $replaced ?? $sql;
                continue;
            }

            $usedParams[$paramName] = $params[$paramName] ?? null;
            $dbArg = str_replace("_", self::sanitizeParameterKey($paramName), $paramSubstName);

            $count = 0;
            $replaced = preg_replace(
                [
                    "/(?<!:):$paramName\b/",
                ],
                [
                    $dbArg,
                ],
                $sql,
                -1,
                $count
            );
            $sql = $replaced ?? $sql;
        }

        self::rejectPositionalParameters($params, array_keys($usedParams));
        if ($strict) {
            self::rejectMissingParameters($missingParams);
        }

        return [$sql, $usedParams];
    }

    /**
     * Accept parameter keys written with a leading colon: [':id' => 1] is the same as ['id' => 1].
     *
     * @param array|null $params
     * @return array
     */
    public static function normalizeParameterKeys(?array $params): array
    {
        $normalized = [];
        foreach ($params ?? [] as $key => $value) {
            $normalized[is_string($key) ? ltrim($key, ':') : $key] = $value;
        }
        return $normalized;
    }

    /**
     * Positional parameters ("?" placeholders) are not supported. A numeric key that no ":0", ":1"...
     * placeholder used would otherwise be silently ignored.
     *
     * @param array $params
     * @param array $usedNames The parameter names found in the SQL
     * @throws InvalidArgumentException
     */
    public static function rejectPositionalParameters(array $params, array $usedNames): void
    {
        $usedNames = array_map('strval', $usedNames);
        foreach (array_keys($params) as $key) {
            if (is_int($key) && !in_array((string)$key, $usedNames, true)) {
                throw new InvalidArgumentException(
                    'Positional parameters ("?") are not supported. Use named placeholders (:name) '
                    . 'and pass the parameters as [\'name\' => value].'
                );
            }
        }
    }

    /**
     * Used when DbPdoDriver::STRICT_PARAMS is set: a placeholder without a value throws
     * instead of being replaced by null.
     *
     * @param array $missingNames The placeholder names found in the SQL that have no value
     * @throws InvalidArgumentException
     */
    public static function rejectMissingParameters(array $missingNames): void
    {
        if (empty($missingNames)) {
            return;
        }
        $names = array_map(fn($name) => ':' . $name, array_unique($missingNames));
        throw new InvalidArgumentException('Missing value for the parameter(s): ' . implode(', ', $names));
    }

    /**
     * Sanitize a parameter key for safe use in SQL
     *
     * Replaces potentially problematic characters (like dots) with underscores
     *
     * @param string $key The parameter key to sanitize
     * @return string The sanitized parameter key
     */
    public static function sanitizeParameterKey(string $key): string
    {
        return str_replace(".", "_", $key);
    }
}
