<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Reconciliation\ConfigurationActions;
use App\Filament\Customer\Reconciliation\Display;
use App\Filament\Customer\Reconciliation\RunActions;
use App\Filament\Customer\Resources\ReconciliationConfigurationResource;
use App\Models\User;
use App\Modules\Reconciliation\ConfigurationStatus;
use App\Modules\Reconciliation\Queries\ConfigurationDetails;
use App\Modules\Reconciliation\Queries\Configurations;
use App\Modules\Transactions\Queries\CustomerSourceIdentity;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\Url;

final class ViewReconciliationConfiguration extends ViewRecord
{
    protected static string $resource = ReconciliationConfigurationResource::class;

    protected string $view = 'filament.customer.reconciliation.configuration';

    #[Url]
    public int $history = 0;

    private ?ConfigurationDetails $details = null;

    public function getTitle(): string
    {
        return $this->configuration()->name;
    }

    protected function getHeaderActions(): array
    {
        $configuration = $this->configuration();

        return [RunActions::start($configuration->id, $configuration->status === ConfigurationStatus::Active && Display::available($configuration)),
            ...ConfigurationActions::manage($configuration)];
    }

    protected function getViewData(): array
    {
        $configuration = $this->configuration();
        $versions = app(CustomerAccess::class)->run(fn (User $actor): array => app(Configurations::class)
            ->versions($actor, $configuration->id, max(0, $this->history), 16));

        $sourceModes = app(CustomerAccess::class)->run(function (User $actor) use ($configuration): array {
            $identity = app(CustomerSourceIdentity::class);

            return [
                $configuration->left['id'] => $identity->find($actor, $configuration->left['id'])->mode?->value,
                $configuration->right['id'] => $identity->find($actor, $configuration->right['id'])->mode?->value,
            ];
        });

        return ['configuration' => $configuration, 'sourceModes' => $sourceModes, 'versions' => array_slice($versions, 0, 15), 'next' => count($versions) === 16 ? $versions[14]->number : null];
    }

    private function configuration(): ConfigurationDetails
    {
        return $this->details ??= app(CustomerAccess::class)->run(fn (User $actor): ConfigurationDetails => app(Configurations::class)
            ->find($actor, (int) $this->getRecord()->getKey()));
    }
}
