<?php

namespace ThreeDevs\QuickPdo;

use PDOException;

/**
 * An SQL or connection error from EzSql: the server's error number as the code (1062 for a
 * duplicate key), its message as the message, and the PDOException it came from as the previous
 * exception. It is a PDOException, so code that catches PDOException catches it too.
 */
class QueryException extends PDOException
{
    private string $sqlState;

    public function __construct(string $message, int $code, string $sqlState = 'HY000', ?PDOException $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->sqlState = $sqlState;
        $this->errorInfo = [$sqlState, $code, $message];
    }

    /** The five-character SQLSTATE, e.g. 23000 for a duplicate key or 42S02 for a missing table. */
    public function getSqlState(): string
    {
        return $this->sqlState;
    }
}
