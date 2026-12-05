<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\NormalizationRunResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\NormalizationRunResource;
use App\Filament\Customer\Transactions\NormalizationActions;
use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Transactions\Queries\CustomerObservationHistory;
use Filament\Resources\Pages\ViewRecord;

final class ViewNormalizationRun extends ViewRecord
{
    protected static string $resource = NormalizationRunResource::class;

    protected string $view = 'filament.customer.transactions.run';

    public function getTitle(): string
    {
        return __('transactions.numbered_run', ['id' => $this->getRecord()->getKey()]);
    }

    protected function getHeaderActions(): array
    {
        return [NormalizationActions::retry(fn (): int => (int) $this->getRecord()->getKey())];
    }

    protected function getViewData(): array
    {
        $run = NormalizationActions::run((int) $this->getRecord()->getKey());
        $access = app(CustomerAccess::class);
        $issues = $run->publishedAt !== null && $access->allows(OrganizationPermission::InvestigateExceptions)
            ? $access->run(fn (User $actor) => app(CustomerObservationHistory::class)->issues($actor, $run->id))
            : null;

        $issues?->withPath(NormalizationActions::runUrl($run->id))->fragment('published-issues');

        return ['run' => $run, 'issues' => $issues, 'original' => $access->allows(OrganizationPermission::DownloadOriginalEvidence)];
    }
}
