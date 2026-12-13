<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Reconciliation\RunActions;
use App\Filament\Customer\Resources\ReconciliationRunResource;
use App\Models\User;
use App\Modules\Reconciliation\Queries\CustomerReconciliation;
use App\Modules\Reconciliation\Queries\ExecutionStatus;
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
        return __('reconciliation.run_number', ['id' => $this->getRecord()->getKey()]);
    }

    protected function getHeaderActions(): array
    {
        return [...RunActions::controls($this->progress()), Action::make('refresh_run')->label(__('reconciliation.refresh'))
            ->color('gray')->action(fn () => null)];
    }

    protected function getViewData(): array
    {
        $status = $this->progress();

        return app(CustomerAccess::class)->run(function (User $actor) use ($status): array {
            $record = app(CustomerReconciliation::class)->runs($actor)->findOrFail($status->run->id);

            return ['status' => $status, 'run' => $status->run,
                'policy' => app(Runs::class)->policyVersion($actor, $status->run->id),
                'leftName' => $record->getAttribute('left_name'), 'rightName' => $record->getAttribute('right_name'),
                'configurationName' => $record->getAttribute('configuration_name')];
        });
    }

    private function progress(): ExecutionStatus
    {
        return $this->snapshot ??= RunActions::status((int) $this->getRecord()->getKey());
    }
}
