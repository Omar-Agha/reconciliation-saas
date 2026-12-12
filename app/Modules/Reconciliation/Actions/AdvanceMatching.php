<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Actions;

use App\Models\User;
use App\Modules\Reconciliation\Execution\ExecutionPage;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Matching\CandidateProof;
use App\Modules\Reconciliation\Matching\CandidateSearch;
use App\Modules\Reconciliation\Matching\ExactReferenceV1;
use App\Modules\Reconciliation\Matching\MatchingRecord;
use App\Modules\Reconciliation\Models\ConfigurationVersion;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunAuthority;
use App\Modules\Reconciliation\Runs\RunSemantics;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Transactions\Money\CurrencyCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class AdvanceMatching
{
    public function __construct(
        private RunAuthority $authority,
        private CandidateSearch $search,
        private ExactReferenceV1 $evaluate,
        private CurrencyCatalog $currencies,
    ) {}

    /** Advance one bounded page or stage barrier without taking any financial action. */
    public function execute(User $actor, int $runId, ?ExecutionPage $page = null): RunDetails
    {
        return $this->authority->forRun($actor, $runId, function (ReconciliationRun $run, User $member): RunDetails {
            if ($run->stage !== RunStage::InputsLoaded || $run->financial_stage === FinancialStage::Cancelled) {
                throw new LogicException('Both input traversals must be sealed before structural search.');
            }
            if ($run->matching_stage === MatchingStage::Evaluated) {
                return RunDetails::fromRun($run);
            }

            $policy = ConfigurationVersion::query()->where('organization_id', $run->organization_id)
                ->where('configuration_id', $run->configuration_id)->findOrFail($run->configuration_version_id)->policy();
            if ($run->strategy_version !== MatchingPolicy::STRATEGY_VERSION) {
                throw new LogicException('The pinned matching strategy version is unavailable.');
            }

            match ($run->matching_stage) {
                MatchingStage::AwaitingSearch => $run->forceFill(['matching_stage' => MatchingStage::Searching])->save(),
                MatchingStage::Searching => $this->searchPage($member, $run, $policy),
                MatchingStage::Evaluating => $this->evaluatePage($run, $policy),
            };

            return RunDetails::fromRun($run);
        }, $page);
    }

    private function searchPage(User $actor, ReconciliationRun $run, MatchingPolicy $policy): void
    {
        $side = $run->searched_left < $run->left_count ? RunSide::Left : RunSide::Right;
        $position = $side === RunSide::Left ? $run->searched_left : $run->searched_right;
        $oppositeSource = $side === RunSide::Left ? $run->right_source_id : $run->left_source_id;
        $inputs = $this->scope('reconciliation_run_records', $run)->where('side', $side->value);
        if ($position !== 0) {
            $previous = $this->evidence($run)->where('f.side', $side->value)->where('f.position', $position)->first();
            if ($previous === null) {
                throw new LogicException('Missing structural search checkpoint.');
            }
            $inputs->whereRowValues(['civil_date', 'transaction_id'], '>', [$previous->civil_date, $previous->transaction_id]);
        }
        $rows = $inputs->orderBy('civil_date')->orderBy('transaction_id')->limit(RunSemantics::MATCHING_PAGE)->get()->all();
        if ($rows !== []) {
            $proofs = $this->search->find($actor, $run, $side, $policy, $rows);
            $findings = [];
            foreach ($rows as $record) {
                $proof = $proofs[$record->transaction_id];
                $findings[] = [
                    'organization_id' => $run->organization_id, 'run_id' => $run->id,
                    'transaction_id' => $record->transaction_id, 'side' => $side->value,
                    'position' => ++$position, 'opposite_source_id' => $oppositeSource,
                    'search_state' => $proof->state->value, 'degree' => $proof->degree,
                    'sample_ids' => '{'.implode(',', $proof->samples).'}', 'blockers' => $proof->blockers,
                ];
            }
            DB::table('reconciliation_run_findings')->insert($findings);
        }
        $run->forceFill(['searched_'.$side->value => $position]);
        if ($run->searched_left === $run->left_count && $run->searched_right === $run->right_count) {
            $run->matching_stage = MatchingStage::Evaluating;
        }
        $run->save();
    }

    private function evaluatePage(ReconciliationRun $run, MatchingPolicy $policy): void
    {
        $side = $run->evaluated_left < $run->left_count ? RunSide::Left : RunSide::Right;
        $position = $side === RunSide::Left ? $run->evaluated_left : $run->evaluated_right;
        $rows = $this->evidence($run)->where('f.side', $side->value)->where('f.position', '>', $position)
            ->orderBy('f.position')->limit(RunSemantics::MATCHING_PAGE)->get();
        $ids = $rows->pluck('sole_transaction_id')->filter()->unique()->all();
        $opposite = $ids === [] ? collect() : $this->evidence($run)->whereIntegerInRaw('f.transaction_id', $ids)
            ->get()->keyBy('transaction_id');

        $outcomes = [];
        foreach ($rows as $row) {
            $other = $opposite->get($row->sole_transaction_id);
            $result = $this->evaluate->evaluate($policy, MatchingRecord::fromRow($row, $this->currencies), CandidateProof::fromRow($row),
                $other === null ? null : MatchingRecord::fromRow($other, $this->currencies),
                $other === null ? null : CandidateProof::fromRow($other));
            $outcomes[] = ['id' => $row->transaction_id, ...$result, 'outcome' => $result['outcome']->value];
        }
        if ($outcomes !== []) {
            DB::update(<<<'SQL'
                UPDATE reconciliation_run_findings f
                SET outcome = changes.outcome, delta_minor = changes.delta_minor,
                    reciprocal_incomplete = changes.reciprocal_incomplete
                FROM jsonb_to_recordset(?::jsonb) AS changes(id bigint, outcome text, delta_minor bigint, reciprocal_incomplete boolean)
                WHERE (f.organization_id, f.run_id, f.transaction_id) = (?, ?, changes.id)
                SQL, [json_encode($outcomes, JSON_THROW_ON_ERROR), $run->organization_id, $run->id]);
        }
        $run->forceFill(['evaluated_'.$side->value => $position + count($outcomes)]);
        if ($run->evaluated_left === $run->left_count && $run->evaluated_right === $run->right_count) {
            $run->matching_stage = MatchingStage::Evaluated;
        }
        $run->save();
    }

    private function evidence(ReconciliationRun $run): Builder
    {
        return $this->scope('reconciliation_run_findings as f', $run, 'f.')
            ->join('reconciliation_run_records as i', fn (JoinClause $join) => $join
                ->on('i.organization_id', 'f.organization_id')->on('i.run_id', 'f.run_id')->on('i.transaction_id', 'f.transaction_id'))
            ->join('normalization_executions as e', fn (JoinClause $join) => $join
                ->on('e.organization_id', 'i.organization_id')->on('e.data_source_id', 'i.source_id')->on('e.id', 'i.creation_execution_id'))
            ->select('i.*', 'e.catalog_version', 'f.degree', 'f.search_state', 'f.blockers', 'f.sole_transaction_id')
            ->selectRaw('to_json(f.sample_ids) as samples_json');
    }

    private function scope(string $table, ReconciliationRun $run, string $prefix = ''): Builder
    {
        return DB::table($table)->where($prefix.'organization_id', $run->organization_id)->where($prefix.'run_id', $run->id);
    }
}
