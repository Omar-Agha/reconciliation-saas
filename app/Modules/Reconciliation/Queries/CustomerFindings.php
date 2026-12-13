<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Models\User;
use App\Modules\Reconciliation\Runs\CapturedInput;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunSide;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class CustomerFindings
{
    /** This is the same projection of a proposal's left disposition used by the sealed report. */
    private const string OUTCOME = 'coalesce(d.apply_disposition, f.outcome)';

    public function __construct(private Runs $runs) {}

    /** @return CursorPaginator<int, stdClass> */
    public function page(User $actor, int $runId, RunSide $side, ?string $outcome): CursorPaginator
    {
        $run = $this->runs->find($actor, $runId);

        return $this->query($run, $side)->when($outcome !== null, fn (Builder $query) => $query->whereRaw(self::OUTCOME.' = ?', [$outcome]))
            ->orderBy('f.position')->cursorPaginate(25, ['*'], 'finding_page')->withQueryString();
    }

    public function find(User $actor, int $runId, RunSide $side, int $transaction): stdClass
    {
        return $this->query($this->runs->find($actor, $runId), $side)->where('f.transaction_id', $transaction)->firstOrFail();
    }

    /** @return array<int,CapturedInput> */
    public function participants(User $actor, int $runId, int $left, int $right): array
    {
        return $this->capturedRecords($actor, $runId, [$left, $right]);
    }

    /** @param list<int> $transactions @return array<int,CapturedInput> */
    public function capturedRecords(User $actor, int $runId, array $transactions): array
    {
        if (count($transactions) > 12) {
            throw new \InvalidArgumentException('Finding evidence is limited to the captured inputs and bounded candidate proof.');
        }
        $run = $this->runs->find($actor, $runId);

        return DB::table('reconciliation_run_records')->where('organization_id', $run->organizationId)
            ->where('run_id', $runId)->whereIntegerInRaw('transaction_id', $transactions)
            ->select('*')->selectRaw("to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS instant_utc")
            ->get()->mapWithKeys(fn (stdClass $row): array => [$row->transaction_id => CapturedInput::fromRow($row)])->all();
    }

    private function query(RunDetails $run, RunSide $side): Builder
    {
        return DB::table('reconciliation_run_findings as f')
            ->join('reconciliation_run_records as i', fn (JoinClause $join) => $join
                ->on('i.organization_id', 'f.organization_id')->on('i.run_id', 'f.run_id')->on('i.transaction_id', 'f.transaction_id'))
            ->leftJoin('reconciliation_run_findings as d', fn (JoinClause $join) => $join
                ->on('d.organization_id', 'f.organization_id')->on('d.run_id', 'f.run_id')
                ->whereRaw("d.transaction_id = CASE WHEN f.outcome IN ('proposal','discrepancy') THEN CASE WHEN f.side = 'left' THEN f.transaction_id ELSE f.sole_transaction_id END END"))
            ->leftJoin('reconciliation_run_records as mate', fn (JoinClause $join) => $join
                ->on('mate.organization_id', 'f.organization_id')->on('mate.run_id', 'f.run_id')
                ->whereRaw("mate.transaction_id = CASE WHEN f.outcome IN ('proposal','discrepancy') THEN f.sole_transaction_id END"))
            ->leftJoinLateral(DB::table('reconciliation_match_participants as claimed')
                ->select('claimed.match_id')
                ->whereRaw("f.outcome = 'already_reconciled'")
                ->whereColumn('claimed.organization_id', 'f.organization_id')->whereColumn('claimed.transaction_id', 'f.transaction_id')
                ->where('claimed.purpose_code', $run->purpose->value)
                ->where('claimed.opened_revision', '<=', $run->allocationRevision)
                ->where(fn (Builder $query) => $query->whereNull('claimed.closed_revision')->orWhere('claimed.closed_revision', '>', $run->allocationRevision))
                ->orderByDesc('claimed.opened_revision')->limit(1), 'prior')
            ->where('f.organization_id', $run->organizationId)->where('f.run_id', $run->id)->where('f.side', $side->value)
            ->when($run->matchingStage !== MatchingStage::Evaluated, fn (Builder $query) => $query->whereRaw('false'))
            ->select('f.position', 'f.transaction_id', 'f.blockers', 'f.search_state', 'f.degree', 'f.reciprocal_incomplete', 'i.ineligibility_mask', 'prior.match_id as previous_match_id',
                'i.civil_date', 'i.amount_minor', 'i.currency_code', 'i.currency_scale', 'i.reference_value', 'i.reference_ambiguous',
                'd.applied_match_id', 'mate.transaction_id as counterpart_id', 'mate.civil_date as counterpart_date',
                'mate.amount_minor as counterpart_minor', 'mate.currency_code as counterpart_currency', 'mate.currency_scale as counterpart_scale')
            ->selectRaw(self::OUTCOME.' AS outcome, to_json(f.sample_ids) AS samples_json,
                CASE WHEN f.outcome = \'discrepancy\' THEN d.delta_minor WHEN d.apply_disposition = \'accepted\' THEN 0 END AS delta_minor');
    }
}
