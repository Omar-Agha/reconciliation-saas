<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\ReconciliationMatchResource;
use App\Models\User;
use App\Modules\Reconciliation\Queries\CustomerFindings;
use App\Modules\Reconciliation\Queries\CustomerReconciliation;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Queries\Runs;
use Filament\Resources\Pages\ViewRecord;

final class ViewReconciliationMatch extends ViewRecord
{
    protected static string $resource = ReconciliationMatchResource::class;

    protected string $view = 'filament.customer.reconciliation.match';

    public function getTitle(): string
    {
        return __('reconciliation.match_number', ['id' => $this->getRecord()->getKey()]);
    }

    protected function getViewData(): array
    {
        $id = (int) $this->getRecord()->getKey();

        return app(CustomerAccess::class)->run(function (User $actor) use ($id): array {
            $record = app(CustomerReconciliation::class)->matches($actor)->findOrFail($id);
            $decision = app(FinancialResults::class)->decisions($actor, $record->run_id, $id - 1, 1, current: true)[0] ?? null;
            abort_unless($decision !== null && $decision->id === $id, 404);
            $inputs = app(CustomerFindings::class)->participants($actor, $record->run_id, $decision->left, $decision->right);

            return ['decision' => $decision, 'left' => $inputs[$decision->left], 'right' => $inputs[$decision->right],
                'leftName' => $record->getAttribute('left_name'), 'rightName' => $record->getAttribute('right_name'),
                'configurationName' => $record->getAttribute('configuration_name'),
                'actorName' => User::query()->whereKey($decision->actorId)->value('name'),
                'policy' => app(Runs::class)->policyVersion($actor, $record->run_id)];
        });
    }
}
