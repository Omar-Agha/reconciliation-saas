<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

final class ExecutionTransaction
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    public function run(Closure $operation, bool $workerPage = false): mixed
    {
        if ($workerPage && DB::transactionLevel() !== 0) {
            throw new LogicException('A reconciliation worker page must own its commit.');
        }

        return DB::transaction(function () use ($operation, $workerPage): mixed {
            if ($workerPage) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
            DB::statement("SET LOCAL lock_timeout = '500ms'");
            DB::statement("SET LOCAL statement_timeout = '3s'");
            if ($workerPage) {
                DB::statement("SET LOCAL transaction_timeout = '10s'");
            }

            return $operation();
        });
    }
}
