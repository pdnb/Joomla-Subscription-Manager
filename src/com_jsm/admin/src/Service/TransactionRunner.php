<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Joomla\Database\DatabaseInterface;

/**
 * One InnoDB transaction per business operation, shared by every billing service of a request.
 *
 * Joomla's MysqliDriver::transactionStart() without a savepoint issues a new BEGIN, which implicitly commits
 * an open transaction. Services therefore never start transactions themselves: they call run(), and a
 * nested run() joins the outer transaction, so an operation such as "place order + reserve coupon +
 * activate a free subscription" commits or rolls back as one unit.
 */
final class TransactionRunner
{
    private int $depth = 0;

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(callable $operation): mixed
    {
        if ($this->depth > 0) {
            return $operation();
        }

        $this->db->transactionStart();
        $this->depth = 1;

        try {
            $result = $operation();
            $this->db->transactionCommit();

            return $result;
        } catch (\Throwable $e) {
            $this->db->transactionRollback();

            throw $e;
        } finally {
            $this->depth = 0;
        }
    }

    public function active(): bool
    {
        return $this->depth > 0;
    }

    /**
     * Reads a row with an exclusive lock held until the transaction ends. Lock order across services is
     * member -> subscription -> order -> coupon -> payment, which keeps concurrent operations deadlock-free.
     * The table name is a code constant and the id an int literal (MySQL has no FOR UPDATE in the builder).
     */
    public function lock(string $table, int $id): ?object
    {
        if ($this->depth === 0) {
            throw new \LogicException('Row locks require an open transaction');
        }

        return $this->db->setQuery(
            'SELECT * FROM ' . $this->db->quoteName($table) . ' WHERE ' . $this->db->quoteName('id') . ' = ' . $id . ' FOR UPDATE'
        )->loadObject() ?: null;
    }
}
