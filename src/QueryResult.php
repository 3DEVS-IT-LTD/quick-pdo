<?php

namespace ThreeDevs\QuickPdo;

use PDOException;
use ThreeDevs\CallReturn\CallReturn;

/**
 * The CallReturn of QuickPdo's query methods. An SQL error is a CallReturn error as always; the
 * error itself is kept, so a caller can read its code or have it thrown:
 *
 *     $user = $db->selectObject($sql, ['id' => $id], true)->orThrow()->get_data();
 */
class QueryResult extends CallReturn
{
    private ?QueryException $exception = null;

    /** @internal Records a failed query. */
    public function add_exception(PDOException $e): self
    {
        $this->add_error($e->getMessage());
        $this->exception = QueryException::from($e);
        return $this;
    }

    /**
     * What went wrong: getCode() is the server's error number (1062 for a duplicate key), getSqlState()
     * the SQLSTATE. Null after a successful query.
     */
    public function getException(): ?QueryException
    {
        if ($this->is_success()) return null;
        return $this->exception ?? new QueryException(implode(' ', $this->get_error_message()), 0);
    }

    /** This result after a successful query; after a failed one, throws its QueryException. */
    public function orThrow(): self
    {
        if ($e = $this->getException()) throw $e;
        return $this;
    }
}
