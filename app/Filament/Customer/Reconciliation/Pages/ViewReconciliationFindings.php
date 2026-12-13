<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Reconciliation\Display;
use App\Filament\Customer\Reconciliation\FindingDetails;
use App\Filament\Customer\Resources\ReconciliationRunResource;
use App\Models\User;
use App\Modules\Reconciliation\Financial\ApplyDisposition;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Matching\FindingOutcome;
use App\Modules\Reconciliation\Queries\CustomerFindings;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Transactions\Queries\CustomerTransactionCatalog;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\Url;

final class ViewReconciliationFindings extends ViewRecord
{
    protected static string $resource = ReconciliationRunResource::class;

    protected string $view = 'filament.customer.reconciliation.findings';

    #[Url]
    public string $side = 'left';

    #[Url]
    public string $outcome = '';

    #[Url]
    public ?int $finding = null;

    public function getTitle(): string
    {
        return __('reconciliation.findings');
    }

    protected function getViewData(): array
    {
        $record = $this->getRecord();
        $id = (int) $record->getKey();
        $options = Display::options('outcomes', [...FindingOutcome::cases(), ...ApplyDisposition::cases()]);
        $side = RunSide::tryFrom($this->side) ?? RunSide::Left;
        $outcome = array_key_exists($this->outcome, $options) ? $this->outcome : null;
        $query = app(CustomerFindings::class);
        $selected = $this->finding;

        return app(CustomerAccess::class)->run(function (User $actor) use ($record, $id, $side, $outcome, $options, $query, $selected): array {
            $finding = $selected === null ? null : $query->find($actor, $id, $side, $selected);
            $details = $finding === null ? null : new FindingDetails($finding);
            $participants = $finding === null ? [] : array_values(array_filter([$finding->transaction_id, $finding->counterpart_id]));
            $evidence = $details === null ? [] : $query->capturedRecords($actor, $id, array_values(array_unique([...$participants, ...$details->proof->samples])));

            return [
                'runId' => $id, 'selectedSide' => $side, 'options' => $options, 'selectedOutcome' => $outcome,
                'ready' => $record->getAttribute('matching_stage') === MatchingStage::Evaluated,
                'published' => $record->getAttribute('financial_stage') === FinancialStage::Completed,
                'leftName' => $record->getAttribute('left_name'), 'rightName' => $record->getAttribute('right_name'),
                'sourceName' => $record->getAttribute($side->value.'_name'),
                'findings' => $query->page($actor, $id, $side, $outcome),
                'selected' => $finding, 'details' => $details, 'evidence' => $evidence,
                'externalIds' => app(CustomerTransactionCatalog::class)->externalIdentifiers($actor, array_keys($evidence)),
            ];
        });
    }
}
