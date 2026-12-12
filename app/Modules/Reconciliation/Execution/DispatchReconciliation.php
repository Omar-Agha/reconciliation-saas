<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

use App\Modules\Reconciliation\Jobs\ExecuteReconciliationRun;
use App\Modules\Reconciliation\Models\RunExecution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final readonly class DispatchReconciliation
{
    public function __construct(private ExecutionTransaction $transactions, private ExecutionLifecycle $lifecycle) {}

    /** @return array{considered:int,reserved:int,errors:int} */
    public function sweep(): array
    {
        $candidates = $this->transactions->run(fn () => $this->due(RunExecution::query())
            ->orderBy('due_at')->orderBy('run_id')->limit(ExecutionTiming::DISPATCH_PAGE)
            ->get(['organization_id', 'run_id', 'revision']));
        $reserved = $errors = 0;
        foreach ($candidates as $candidate) {
            try {
                $reserved += (int) $this->dispatch($candidate->organization_id, $candidate->run_id, $candidate->revision);
            } catch (Throwable) {
                $errors++;
                Log::warning('reconciliation.recovery_unavailable', [
                    'organization_id' => $candidate->organization_id, 'run_id' => $candidate->run_id, 'revision' => $candidate->revision,
                ]);
            }
        }

        return ['considered' => $candidates->count(), 'reserved' => $reserved, 'errors' => $errors];
    }

    public function dispatch(int $organizationId, int $runId, int $revision): bool
    {
        return $this->transactions->run(function () use ($organizationId, $runId, $revision): bool {
            $base = RunExecution::forRun($organizationId, $runId)->where('revision', $revision);
            $execution = $this->due(clone $base)->lock('for no key update skip locked')->first();
            if ($execution === null) {
                return false;
            }
            if ($execution->state === ExecutionState::Processing) {
                if (! $this->lifecycle->release($execution, ExecutionFailure::WorkerInterrupted)) {
                    return false;
                }
            }

            $delivery = (string) Str::uuid();
            $changed = $base->where('state', ExecutionState::Pending->value)->whereRaw('available_at <= clock_timestamp() AND due_at <= clock_timestamp()')
                ->update([
                    'delivery_id' => $delivery, 'deliveries' => DB::raw('deliveries + 1'),
                    'due_at' => DB::raw('clock_timestamp() + make_interval(secs => '.ExecutionTiming::RESERVATION_SECONDS.')'),
                ]);
            if ($changed !== 1) {
                return false;
            }

            DB::afterCommit(static function () use ($organizationId, $runId, $revision, $delivery): void {
                try {
                    Bus::dispatch((new ExecuteReconciliationRun($organizationId, $runId, $revision, $delivery))
                        ->onConnection('redis')->onQueue('default'));
                } catch (Throwable) {
                    Log::warning('reconciliation.dispatch_failed', [
                        'organization_id' => $organizationId, 'run_id' => $runId, 'revision' => $revision,
                    ]);
                }
            });

            return true;
        });
    }

    /**
     * @param  Builder<RunExecution>  $query
     * @return Builder<RunExecution>
     */
    private function due(Builder $query): Builder
    {
        return $query->whereIn('state', [ExecutionState::Pending->value, ExecutionState::Processing->value])
            ->whereRaw('due_at <= statement_timestamp()');
    }
}
