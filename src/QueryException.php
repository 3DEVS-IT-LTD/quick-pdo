<?php

namespace ThreeDevs\QuickPdo;

use PDOException;

/**
 * An SQL or connection error from EzSql, or from QueryResult::orThrow(): the server's error
 * number as the code (1062 for a duplicate key), its message as the message, and the
 * PDOException it came from as the previous exception. It is a PDOException, so code that
 * catches PDOException catches it too.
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

    /** The server's code, message and SQLSTATE, as native mysqli reported them. */
    public static function from(PDOException $e): self
    {
        if ($e instanceof self) return $e;

        $info = $e->errorInfo;
        if (is_array($info) && isset($info[1], $info[2])) {
            return new self((string)$info[2], (int)$info[1], (string)($info[0] ?? 'HY000'), $e);
        }
        // "SQLSTATE[HY000] [2002] Connection refused"
        if (preg_match('/^SQLSTATE\[(\w+)\]\s*\[(\d+)\]\s*(.*)$/s', $e->getMessage(), $m)) {
            return new self($m[3], (int)$m[2], $m[1], $e);
        }
        // PDO's own errors, e.g. HY093 for a missing or unknown parameter.
        $sqlstate = is_array($info) && !empty($info[0]) ? (string)$info[0] : 'HY000';
        return new self($e->getMessage(), (int)$e->getCode(), $sqlstate, $e);
    }

    /** The five-character SQLSTATE, e.g. 23000 for a duplicate key or 42S02 for a missing table. */
    public function getSqlState(): string
    {
        return $this->sqlState;
    }
}
