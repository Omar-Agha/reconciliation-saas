<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Reconciliation\RunActions;
use App\Filament\Customer\Resources\ReconciliationRunResource;
use App\Models\User;
use App\Modules\Reconciliation\Queries\FinancialResults;
use Filament\Resources\Pages\ViewRecord;

final class ViewReconciliationReport extends ViewRecord
{
    protected static string $resource = ReconciliationRunResource::class;

    protected string $view = 'filament.customer.reconciliation.report';

    public function getTitle(): string
    {
        return __('reconciliation.report');
    }

    protected function getViewData(): array
    {
        $id = (int) $this->getRecord()->getKey();
        abort_unless(RunActions::status($id)->reportAvailable, 404);
        $report = app(CustomerAccess::class)->run(fn (User $actor) => app(FinancialResults::class)->report($actor, $id));
        abort_if($report === null, 404);

        return ['report' => $report, 'runId' => $id, 'run' => $report->run,
            'configurationName' => $this->getRecord()->getAttribute('configuration_name'),
            'policyNumber' => $this->getRecord()->getAttribute('policy_number'),
            'leftName' => $this->getRecord()->getAttribute('left_name'), 'rightName' => $this->getRecord()->getAttribute('right_name')];
    }
}
