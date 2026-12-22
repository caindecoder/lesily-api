<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;

trait RecordsQueriesByDepth
{
    /**
     * Run $act recording every SQL statement with the transaction depth at the
     * moment it executed. DB::listen sees what getQueryLog cannot: the log
     * stores text only, and BEGIN/SAVEPOINT never enter it — so depth is the
     * only observable that distinguishes a held lock from an autocommit one.
     * `transactions` counts only TOP-LEVEL begins (event-time level exactly one
     * above ambient) — interior savepoints (e.g. createOrFirst's) are not a
     * second transaction. The count is REQUEST-WIDE: every top-level begin
     * during $act, not just the interactor under test.
     *
     * @return array{ambient: int, queries: array<int, array{sql: string, bindings: array<int, mixed>, depth: int}>, transactions: int}
     */
    protected function recordedQueriesDuring(callable $act): array
    {
        $ambient = DB::transactionLevel();
        $queries = [];
        $transactionsBegun = 0;
        DB::listen(function (QueryExecuted $queryExecuted) use (&$queries): void {
            $queries[] = [
                'sql' => strtolower($queryExecuted->sql),
                'bindings' => $queryExecuted->bindings,
                'depth' => DB::transactionLevel(),
            ];
        });
        Event::listen(TransactionBeginning::class, function () use (&$transactionsBegun, $ambient): void {
            if (DB::transactionLevel() === $ambient + 1) {
                $transactionsBegun++;
            }
        });

        $act();

        return ['ambient' => $ambient, 'queries' => $queries, 'transactions' => $transactionsBegun];
    }
}
