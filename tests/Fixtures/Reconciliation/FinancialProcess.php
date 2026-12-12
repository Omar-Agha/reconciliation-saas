<?php

declare(strict_types=1);

namespace Tests\Fixtures\Reconciliation;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class FinancialProcess
{
    public static function worker(RunFixture $fixture, string $name, string $mode, int $id, ?User $actor = null, ?string $requestId = null): Process
    {
        return new Process([
            PHP_BINARY, base_path('tests/Fixtures/Reconciliation/run-process.php'),
            $name, $mode, (string) ($actor ?? $fixture->actor)->id, (string) $fixture->organizationId,
            (string) $id, $requestId ?? (string) Str::uuid(),
        ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test',
            'DB_URL' => '', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array'], timeout: 15);
    }

    public static function waitForLock(Process $worker, string $name, string $relation): void
    {
        $worker->start();
        $deadline = hrtime(true) + 8_000_000_000;
        do {
            DB::statement('SELECT pg_stat_clear_snapshot()');
            if (DB::table('pg_stat_activity')->where('application_name', $name)->where('wait_event_type', 'Lock')
                ->where('query', 'like', '%'.$relation.'%')->exists()) {
                return;
            }
            usleep(5_000);
        } while ($worker->isRunning() && hrtime(true) < $deadline);

        throw new RuntimeException('Contender did not wait for '.$relation.'. '.$worker->getErrorOutput().$worker->getOutput());
    }

    public static function result(Process $worker): mixed
    {
        if ($worker->wait() !== 0) {
            throw new RuntimeException('Financial worker failed. '.$worker->getErrorOutput().$worker->getOutput());
        }

        return json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
