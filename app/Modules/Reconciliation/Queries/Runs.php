<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Models\User;
use App\Modules\Reconciliation\Matching\CandidateProof;
use App\Modules\Reconciliation\Matching\FindingOutcome;
use App\Modules\Reconciliation\Models\ConfigurationVersion;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\ReconciliationAccess;
use App\Modules\Reconciliation\Runs\CapturedInput;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Transactions\PreparedCivilDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class Runs
{
    public function __construct(private ReconciliationAccess $access) {}

    /** @return list<RunDetails> */
    public function page(User $actor, int $afterId = 0, int $limit = 50): array
    {
        $scope = $this->scope($actor);
        $this->validateLimit($limit);
        if ($afterId < 0) {
            throw new InvalidArgumentException('Invalid reconciliation run cursor.');
        }

        return $scope->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get()
            ->map(RunDetails::fromRun(...))->values()->all();
    }

    public function find(User $actor, int $runId): RunDetails
    {
        return RunDetails::fromRun($this->scope($actor)->findOrFail($runId));
    }

    public function policyVersion(User $actor, int $runId): PolicyVersion
    {
        $run = $this->scope($actor)->findOrFail($runId);

        return PolicyVersion::fromVersion(ConfigurationVersion::query()->where('organization_id', $run->organization_id)
            ->where('configuration_id', $run->configuration_id)->findOrFail($run->configuration_version_id));
    }

    /** @return list<MatchingFinding> */
    public function findings(User $actor, int $runId, RunSide $side, int $afterPosition = 0, int $limit = 50): array
    {
        $run = $this->scope($actor)->findOrFail($runId);
        $this->validateLimit($limit);
        if ($afterPosition < 0) {
            throw new InvalidArgumentException('Invalid reconciliation finding cursor.');
        }
        $sealed = $run->matching_stage === MatchingStage::Evaluated;

        return DB::table('reconciliation_run_findings as f')
            ->where('f.organization_id', $run->organization_id)->where('f.run_id', $runId)
            ->where('f.side', $side->value)->where('f.position', '>', $afterPosition)
            ->join('reconciliation_run_records as i', fn (JoinClause $join) => $join
                ->on('i.organization_id', 'f.organization_id')->on('i.run_id', 'f.run_id')->on('i.transaction_id', 'f.transaction_id'))
            ->leftJoin('reconciliation_run_findings as opposite', fn (JoinClause $join) => $join
                ->on('opposite.organization_id', 'f.organization_id')->on('opposite.run_id', 'f.run_id')
                ->on('opposite.transaction_id', 'f.sole_transaction_id'))
            ->select('f.*', 'opposite.blockers as reciprocal_blockers')
            ->selectRaw('to_json(f.sample_ids) as samples_json, i.reference_value IS NULL AND NOT i.reference_ambiguous AS reference_missing')
            ->orderBy('f.position')->limit($limit)->get()
            ->map(static fn ($row): MatchingFinding => new MatchingFinding(
                $row->transaction_id, $row->position, $row->opposite_source_id, CandidateProof::fromRow($row),
                $row->reference_missing, $sealed ? FindingOutcome::from($row->outcome) : null,
                $sealed && $row->reciprocal_incomplete, $row->reciprocal_blockers ?? 0,
                $sealed && $row->delta_minor !== null ? (string) $row->delta_minor : null,
            ))->values()->all();
    }

    /**
     * Read materialized records. A cursor here is presentation-only and cannot change input loading.
     *
     * @param  array{date:string,id:int}|null  $after
     * @return list<CapturedInput>
     */
    public function inputs(User $actor, int $runId, RunSide $side, ?array $after = null, int $limit = 50): array
    {
        $run = $this->scope($actor)->findOrFail($runId);
        $this->validateLimit($limit);
        $query = DB::table('reconciliation_run_records')->where('organization_id', $run->organization_id)
            ->where('run_id', $run->id)->where('side', $side->value);
        if ($after !== null) {
            PreparedCivilDate::validate($after['date']);
            if ($after['id'] < 1) {
                throw new InvalidArgumentException('Invalid reconciliation input cursor.');
            }
            $query->whereRowValues(['civil_date', 'transaction_id'], '>', [$after['date'], $after['id']]);
        }

        return $query->select('*')
            ->selectRaw('to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS instant_utc')
            ->orderBy('civil_date')->orderBy('transaction_id')->limit($limit)->get()
            ->map(CapturedInput::fromRow(...))->values()->all();
    }

    /** @return Builder<ReconciliationRun> */
    private function scope(User $actor): Builder
    {
        return ReconciliationRun::query()->where('organization_id', $this->access->organizationForRead($actor));
    }

    private function validateLimit(int $limit): void
    {
        if ($limit < 1 || $limit > 128) {
            throw new InvalidArgumentException('Invalid reconciliation page size.');
        }
    }
}
