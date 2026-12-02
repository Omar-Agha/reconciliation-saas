<?php

declare(strict_types=1);

namespace App\Filament\Platform\Widgets;

use App\Models\User;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class PlatformOverview extends StatsOverviewWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof User && $actor->canAccessPlatform();
    }

    protected function getStats(): array
    {
        return [
            Stat::make(__('Organizations'), Organization::query()->count())->icon(Heroicon::OutlinedBuildingOffice2),
            Stat::make(__('Users'), User::query()->count())->icon(Heroicon::OutlinedUsers),
            Stat::make(__('Memberships'), OrganizationMembership::query()->count())->icon(Heroicon::OutlinedIdentification),
        ];
    }
}
