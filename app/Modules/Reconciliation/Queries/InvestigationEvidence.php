<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Models\User;
use App\Modules\Reconciliation\ReconciliationAccess;
use App\Modules\Reconciliation\Runs\RunSide;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class InvestigationEvidence
{
    public function __construct(private ReconciliationAccess $access) {}

    /** Join only at an attached anchor (left for pairs and accepted matches). */
    public function summaries(User $actor): Builder
    {
        return DB::table('reconciliation_run_records as i')
            ->where('i.organization_id', $this->access->organizationForRead($actor))
            ->join('reconciliation_run_findings as f', fn (JoinClause $join) => $join
                ->on('f.organization_id', 'i.organization_id')->on('f.run_id', 'i.run_id')->on('f.transaction_id', 'i.transaction_id'))
            ->select('i.organization_id', 'i.run_id', 'i.transaction_id', 'i.reference_value', 'i.amount_minor',
                'i.currency_code', 'i.currency_scale', 'f.delta_minor')
            ->selectRaw('coalesce(f.apply_disposition, f.outcome) as outcome');
    }

    public function matchRun(User $actor, int $match): int
    {
        $run = DB::table('reconciliation_matches')->where('organization_id', $this->access->organizationForRead($actor))
            ->where('id', $match)->value('run_id');
        abort_if($run === null, 404);

        return (int) $run;
    }

    /** @param list<int> $transactions @return array<int,int> */
    public function allocations(User $actor, RunDetails $run, array $transactions, ?int $revision = null): array
    {
        abort_if(count($transactions) > 50, 422);
        $organization = $this->access->organizationForRead($actor);
        abort_unless($organization === $run->organizationId, 404);

        return DB::table('reconciliation_match_participants')->where('organization_id', $organization)
            ->where('purpose_code', $run->purpose->value)->whereIntegerInRaw('transaction_id', $transactions)
            ->when($revision === null, fn (Builder $query) => $query->whereNull('closed_revision'),
                fn (Builder $query) => $query->where('opened_revision', '<=', $revision)
                    ->where(fn (Builder $interval) => $interval->whereNull('closed_revision')->orWhere('closed_revision', '>', $revision)))
            ->pluck('match_id', 'transaction_id')->all();
    }

    public function revision(User $actor, RunDetails $run, bool $lock = false): int
    {
        $organization = $this->access->organizationForRead($actor);
        abort_unless($organization === $run->organizationId, 404);
        $row = DB::table('reconciliation_purposes')->where('organization_id', $organization)->where('purpose_code', $run->purpose->value);
        if ($lock) {
            (clone $row)->sharedLock()->firstOrFail(['purpose_code']);
        }

        return (int) $row->value('allocation_revision');
    }

    public function checkedFinding(User $actor, int $run, int $left): ?stdClass
    {
        return DB::table('reconciliation_run_findings')->where('organization_id', $this->access->organizationForRead($actor))
            ->where('run_id', $run)->where('side', RunSide::Left->value)->where('transaction_id', $left)
            ->whereNotNull('apply_disposition')
            ->first(['apply_evidence', 'apply_checked_revision', 'apply_left_cutoff', 'apply_right_cutoff']);
    }
}
