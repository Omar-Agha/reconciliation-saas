<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Jobs\ExecuteReconciliationRun;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Phase 4.5 job and transaction event probe, loaded only by the disposable runtime. */
final class WorkerProbe extends ServiceProvider
{
    private ?int $run = null;

    private int $started = 0;

    private int $pageStarted = 0;

    private int $lastQuery = 0;

    private bool $workerPage = false;

    private array $queries = [];

    private array $lockAcquiredAt = [];

    private array $sampleCounts = [];

    private ?int $applyPosition = null;

    public function boot(): void
    {
        require __DIR__.'/target.php';
        if (! in_array('horizon:work', $_SERVER['argv'], true)) {
            return;
        }

        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            $payload = $event->job->payload();
            if (($payload['displayName'] ?? null) !== ExecuteReconciliationRun::class) {
                return;
            }
            $command = unserialize($payload['data']['command'], ['allowed_classes' => [ExecuteReconciliationRun::class]]);
            $this->run = $command->runId;
            $this->started = hrtime(true);
            $this->write('start', ['job' => $event->job->uuid(), 'push' => (float) $payload['pushedAt']]);
        });
        Event::listen(JobProcessed::class, function (): void {
            if ($this->run !== null) {
                $this->write('stop', [
                    'elapsed_ms' => (hrtime(true) - $this->started) / 1e6,
                    'php_bytes' => memory_get_peak_usage(true), 'rss_bytes' => getrusage()['ru_maxrss'],
                ]);
                $this->run = null;
            }
        });

        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            if ($this->run !== null && $event->connection->transactionLevel() === 1) {
                $this->pageStarted = hrtime(true);
                $this->queries = [];
                $this->lockAcquiredAt = [];
                $this->workerPage = false;
                $this->applyPosition = null;
            }
        });
        DB::listen($this->query(...));
        Event::listen([TransactionCommitted::class, TransactionRolledBack::class], function ($event): void {
            if ($this->run === null || ! $this->workerPage || $event->connection->transactionLevel() !== 0) {
                return;
            }
            $end = hrtime(true);
            $this->write($event instanceof TransactionCommitted ? 'commit' : 'rollback', [
                'elapsed_ms' => ($end - $this->pageStarted) / 1e6,
                'tail_ms' => ($end - $this->lastQuery) / 1e6,
                'queries' => $this->queries,
                'held_ms' => (object) array_map(static fn (int $acquired): float => ($end - $acquired) / 1e6, $this->lockAcquiredAt),
            ]);
            $this->workerPage = false;
        });
    }

    private function query(QueryExecuted $event): void
    {
        if (! $this->run) {
            return;
        }
        $sql = strtolower(ltrim($event->sql));
        if (str_starts_with($sql, 'set transaction isolation level read committed')) {
            $this->workerPage = true;
        }
        if (! $this->workerPage) {
            return;
        }

        $label = match (true) {
            str_contains($sql, ' for share') && str_contains($sql, 'from "data_sources"') => 'source_lock',
            str_contains($sql, ' for no key update') && str_contains($sql, 'from "reconciliation_purposes"') => 'purpose_lock',
            str_contains($sql, ' for no key update') && str_contains($sql, 'from "reconciliation_runs"') => 'run_lock',
            str_contains($sql, 'required_seen') => 'live_evidence',
            str_contains($sql, 'f.sole_transaction_id as counterpart') => 'proposal_read',
            str_contains($sql, 'hit.evidence_count') => 'candidate_probe',
            str_contains($sql, 'as occurred_at_evidence') => 'historical_inputs',
            str_contains($sql, 'from "reconciliation_match_participants"') => 'current_claims',
            str_starts_with($sql, 'insert into reconciliation_matches') => 'match_insert',
            str_starts_with($sql, 'insert into reconciliation_match_participants') => 'claim_insert',
            str_starts_with($sql, 'insert into "reconciliation_run_findings"') => 'findings_insert',
            str_starts_with($sql, 'update reconciliation_run_findings') => 'findings_update',
            str_starts_with($sql, 'update "reconciliation_runs"') => 'checkpoint',
            str_starts_with($sql, 'update "reconciliation_purposes"') => 'revision',
            str_starts_with($sql, 'insert into "audit_events"') => 'audit_insert',
            default => 'other',
        };
        $this->queries[] = [$label, $event->time];
        $this->lastQuery = hrtime(true);
        if (in_array($label, ['source_lock', 'purpose_lock', 'run_lock'], true)) {
            $this->lockAcquiredAt[$label] = $this->lastQuery;
        }
        if ($label === 'proposal_read') {
            $this->applyPosition = (int) $event->bindings[3];
        }
        if ($label === 'checkpoint' && $this->applyPosition !== null && getenv('AUDIT472B_TRACE_COMMIT') === '1') {
            $this->traceApplyCommit($event);
        }
        if (in_array($label, ['historical_inputs', 'candidate_probe', 'proposal_read', 'live_evidence', 'current_claims'], true)
            && (str_starts_with($sql, 'select ') || str_starts_with($sql, 'with '))) {
            $key = $this->run.':'.$label;
            $seen = $this->sampleCounts[$key] = ($this->sampleCounts[$key] ?? 0) + 1;
            if (in_array($seen, [1, 8, 100, 1000], true)) {
                $this->write('sample', ['label' => $label, 'ordinal' => $seen, 'sql' => $event->sql, 'bindings' => $event->bindings]);
            }
        }
    }

    private function traceApplyCommit(QueryExecuted $event): void
    {
        // Sample actual COMMIT on early and later pages, including submillisecond checks.
        if ($this->applyPosition !== 32 && $this->applyPosition % 512 !== 0) {
            return;
        }
        $pdo = $event->connection->getPdo();
        $stats = $pdo->query(<<<'SQL'
            SELECT clock_timestamp() AS recorded_at, pg_backend_pid() AS backend,
                   s.n_live_tup, s.n_mod_since_analyze, s.last_analyze, s.last_autoanalyze,
                   c.reltuples, c.relpages,
                   (SELECT json_object_agg(attname, json_build_object('distinct', n_distinct, 'mcv_frequencies', most_common_freqs))
                    FROM pg_stats WHERE schemaname = 'public' AND tablename = 'audit_events'
                      AND attname IN ('actor_user_id', 'action', 'target_id')) AS columns
            FROM pg_stat_user_tables s JOIN pg_class c ON c.oid = s.relid
            WHERE s.relid = 'audit_events'::regclass
            SQL)->fetch(PDO::FETCH_ASSOC);
        $this->write('deferred_plan_sample', ['through' => $this->applyPosition, 'audit_stats' => $stats]);
        $pdo->exec("SET LOCAL auto_explain.log_min_duration = '0ms'");
    }

    private function write(string $event, array $data): void
    {
        file_put_contents(getenv('AUDIT471_OUTPUT').'/worker.jsonl',
            json_encode(['event' => $event, 'run' => $this->run, 'unix' => microtime(true), 'pid' => getmypid(), ...$data], JSON_THROW_ON_ERROR)
            .PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}
