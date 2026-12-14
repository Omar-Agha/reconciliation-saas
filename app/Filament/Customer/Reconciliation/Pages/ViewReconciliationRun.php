<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Reconciliation\RunActions;
use App\Filament\Customer\Resources\ReconciliationRunResource;
use App\Models\User;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Queries\ExecutionStatus;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Queries\Runs;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

final class ViewReconciliationRun extends ViewRecord
{
    protected static string $resource = ReconciliationRunResource::class;

    protected string $view = 'filament.customer.reconciliation.run';

    private ?ExecutionStatus $snapshot = null;

    public function getTitle(): string
    {
        return (string) $this->getRecord()->getAttribute('configuration_name');
    }

    protected function getHeaderActions(): array
    {
        return [...RunActions::controls($this->progress()), Action::make('refresh_run')->label(__('reconciliation.refresh'))
            ->visible(fn (): bool => $this->progress()->state !== ExecutionState::Completed)->color('gray')->action(fn () => null)];
    }

    protected function getViewData(): array
    {
        $status = $this->progress();

        return app(CustomerAccess::class)->run(function (User $actor) use ($status): array {
            $record = $this->getRecord();

            return ['status' => $status, 'run' => $status->run,
                'policy' => $status->reportAvailable ? app(Runs::class)->policyVersion($actor, $status->run->id) : null,
                'policyNumber' => $record->getAttribute('policy_number'),
                'report' => $status->reportAvailable ? app(FinancialResults::class)->report($actor, $status->run->id) : null,
                'leftName' => $record->getAttribute('left_name'), 'rightName' => $record->getAttribute('right_name'),
                'configurationName' => $record->getAttribute('configuration_name')];
        });
    }

    private function progress(): ExecutionStatus
    {
        return $this->snapshot ??= RunActions::status((int) $this->getRecord()->getKey());
    }
}
