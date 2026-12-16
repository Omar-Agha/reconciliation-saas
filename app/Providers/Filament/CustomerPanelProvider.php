<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\AuthorizePanelAccess;
use App\Filament\Customer\Pages\Dashboard;
use App\Filament\Customer\Pages\Invitations;
use App\Filament\Customer\Pages\OrganizationSettings;
use App\Filament\Customer\Pages\RedirectToOnboarding;
use App\Filament\Customer\Pages\Team;
use App\Filament\Customer\Resources\DataSourceResource;
use App\Filament\Customer\Resources\ExceptionCaseResource;
use App\Filament\Customer\Resources\FinancialTransactionResource;
use App\Filament\Customer\Resources\ImportBatchResource;
use App\Filament\Customer\Resources\MappingTemplateResource;
use App\Filament\Customer\Resources\NormalizationRunResource;
use App\Filament\Customer\Resources\ReconciliationConfigurationResource;
use App\Filament\Customer\Resources\ReconciliationMatchResource;
use App\Filament\Customer\Resources\ReconciliationRunResource;
use App\Modules\Tenancy\Models\Organization;
use Filament\Actions\Action;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;

class CustomerPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('customer')
            ->path('app')
            ->brandName(fn (): string => (string) config('app.name'))
            ->colors(['primary' => Color::Teal])
            ->maxContentWidth(Width::SevenExtraLarge)
            ->tenant(Organization::class)
            ->tenantRegistration(RedirectToOnboarding::class)
            ->tenantMenuItems([
                'register' => fn (Action $action): Action => $action->url(route('organizations.create')),
            ])
            ->userMenuItems([
                'profile' => fn (Action $action): Action => $action->label(__('Account settings'))->url(route('account.edit')),
                'logout' => fn (Action $action): Action => $action->url(route('logout')),
            ])
            ->pages([
                Dashboard::class,
                OrganizationSettings::class,
                Team::class,
                Invitations::class,
            ])
            ->resources([DataSourceResource::class, ImportBatchResource::class, MappingTemplateResource::class, FinancialTransactionResource::class, NormalizationRunResource::class,
                ReconciliationConfigurationResource::class, ReconciliationRunResource::class, ReconciliationMatchResource::class, ExceptionCaseResource::class])
            ->navigationGroups([__('Data Management'), __('transactions.navigation'), __('reconciliation.navigation'), __('Organization')])
            ->middleware(['web', DispatchServingFilamentEvent::class])
            ->authMiddleware(['auth', 'verified', AuthorizePanelAccess::class], isPersistent: true);
    }
}
