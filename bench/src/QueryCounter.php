<?php

declare(strict_types=1);

namespace Commerz\Bench;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;

/**
 * Lightweight zero-allocation SQL statement counter bound to a single connection.
 */
final class QueryCounter
{
    private int $count = 0;

    private bool $installed = false;

    public function __construct(private readonly Connection $connection) {}

    public function start(): void
    {
        $this->count = 0;

        if ($this->installed) {
            return;
        }

        $this->connection->listen(function (QueryExecuted $_query): void {
            $this->count++;
        });
        $this->installed = true;
    }

    public function reset(): void
    {
        $this->count = 0;
    }

    public function count(): int
    {
        return $this->count;
    }
}
