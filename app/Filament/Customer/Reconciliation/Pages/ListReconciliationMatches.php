<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\ReconciliationMatchResource;
use App\Filament\Customer\Resources\ReconciliationRunResource;
use App\Models\User;
use App\Modules\Reconciliation\Queries\Runs;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Livewire\Attributes\Url;

final class ListReconciliationMatches extends ListRecords
{
    protected static string $resource = ReconciliationMatchResource::class;

    #[Url]
    public ?int $run = null;

    protected function getHeaderActions(): array
    {
        if ($this->run === null) {
            return [];
        }
        app(CustomerAccess::class)->run(fn (User $actor) => app(Runs::class)->find($actor, $this->run));

        return [Action::make('run')->label(__('reconciliation.back_run'))
            ->url(ReconciliationRunResource::getUrl('view', ['record' => $this->run]))];
    }
}
