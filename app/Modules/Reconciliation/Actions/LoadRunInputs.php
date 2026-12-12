<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Actions;

use App\Models\User;
use App\Modules\Reconciliation\Execution\ExecutionPage;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\CapturedInput;
use App\Modules\Reconciliation\Runs\HistoricalAvailability;
use App\Modules\Reconciliation\Runs\HistoricalAvailabilityUnavailable;
use App\Modules\Reconciliation\Runs\RunAuthority;
use App\Modules\Reconciliation\Runs\RunFailure;
use App\Modules\Reconciliation\Runs\RunSemantics;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Transactions\Queries\PublishedInputs;
use Illuminate\Support\Facades\DB;

final readonly class LoadRunInputs
{
    public function __construct(
        private RunAuthority $authority,
        private PublishedInputs $inputs,
        private HistoricalAvailability $availability,
    ) {}

    /** Load or finish at most one page. The caller cannot supply a side, cursor or record payload. */
    public function execute(User $actor, int $runId, ?ExecutionPage $page = null): RunDetails
    {
        return $this->authority->forRun($actor, $runId, function (ReconciliationRun $run, User $member): RunDetails {
            if ($run->stage !== RunStage::LoadingInputs || $run->financial_stage === FinancialStage::Cancelled) {
                return RunDetails::fromRun($run);
            }

            $side = $run->left_done ? RunSide::Right : RunSide::Left;
            $scope = $run->side($side);
            $remaining = RunSemantics::MAX_INPUTS_PER_SIDE - $scope['count'];
            $take = min($remaining, RunSemantics::INPUTS_PER_PAGE);
            $inputs = $this->inputs->page(
                $member, $run->publishedBoundary(), $scope['sourceId'], $scope['from'], $scope['through'],
                $run->currency_code, $run->cursor($side), $take + 1,
            );

            $exhausted = count($inputs) <= $take;
            if (! $exhausted && $take === $remaining) {
                return $this->fail($run, RunFailure::ScopeExceeded);
            }
            $inputs = array_slice($inputs, 0, $take);

            try {
                $claimed = array_fill_keys($this->availability->claimed(
                    $run->organization_id, $run->purpose_code, $run->allocation_revision,
                    array_map(static fn ($input): int => $input->transactionId, $inputs),
                ), true);
            } catch (HistoricalAvailabilityUnavailable) {
                return $this->fail($run, RunFailure::AvailabilityUnavailable);
            }

            $changes = [$side->value.'_done' => $exhausted];
            if ($inputs !== []) {
                $rows = [];
                foreach ($inputs as $input) {
                    $rows[] = CapturedInput::columns($run, $side, $input, ! isset($claimed[$input->transactionId]));
                }
                DB::table('reconciliation_run_records')->insert($rows);
                $last = $inputs[array_key_last($inputs)];
                $changes[$side->value.'_cursor_date'] = $last->civilDate;
                $changes[$side->value.'_cursor_id'] = $last->transactionId;
                $changes[$side->value.'_count'] = $scope['count'] + count($inputs);
            }
            if ($side === RunSide::Right && $exhausted) {
                $changes['stage'] = RunStage::InputsLoaded;
            }
            $run->forceFill($changes)->save();

            return RunDetails::fromRun($run);
        }, $page);
    }

    private function fail(ReconciliationRun $run, RunFailure $reason): RunDetails
    {
        $run->forceFill(['stage' => RunStage::Failed, 'failure_code' => $reason])->save();

        return RunDetails::fromRun($run);
    }
}
