<?php

declare(strict_types=1);

namespace App\Filament\Customer\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Models\User;
use App\Modules\Ingestion\Queries\IngestionOverviewQuery;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\TenantContext;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    protected string $view = 'filament.customer.dashboard';

    public static function canAccess(): bool
    {
        return app(CustomerAccess::class)->allows(OrganizationPermission::ViewOrganization);
    }

    /**
     * @return array<string,mixed>
     */
    protected function getViewData(): array
    {
        return app(CustomerAccess::class)->run(fn (User $actor, TenantContext $context): array => [
            'name' => $context->organization()->name,
            'role' => $context->membership()->role->label(),
            'overview' => app(IngestionOverviewQuery::class)->forActor($actor),
        ]);
    }
}
