<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\ReconciliationMatchResource;
use App\Filament\Customer\Resources\ReconciliationRunResource;
use App\Models\User;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Queries\Runs;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

final class ListReconciliationMatches extends ListRecords
{
    protected static string $resource = ReconciliationMatchResource::class;

    #[Url]
    public ?int $run = null;

    /** @var array<int,string>|null */
    private ?array $evidence = null;

    public function currentEvidence(int $matchId): string
    {
        if ($this->evidence === null) {
            $records = $this->getTableRecords();
            $rows = $records instanceof Collection ? $records : $records->items();
            $ids = [];
            foreach ($rows as $record) {
                $ids[] = (int) $record->getKey();
            }
            $this->evidence = app(CustomerAccess::class)->run(
                fn (User $actor): array => app(FinancialResults::class)->listEvidence($actor, $ids),
            );
        }

        return $this->evidence[$matchId] ?? 'unavailable';
    }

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
