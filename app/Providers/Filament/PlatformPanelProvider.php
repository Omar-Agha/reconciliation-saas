<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\AuthorizePanelAccess;
use App\Filament\Platform\Pages\Memberships;
use App\Filament\Platform\Pages\Organizations;
use App\Filament\Platform\Pages\Users;
use App\Filament\Platform\Widgets\PlatformOverview;
use Filament\Actions\Action;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Route;

class PlatformPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('platform')
            ->path('admin')
            ->brandName(fn (): string => __('Platform administration'))
            ->colors(['primary' => Color::Indigo])
            ->maxContentWidth(Width::SevenExtraLarge)
            ->userMenuItems([
                'profile' => fn (Action $action): Action => $action->label(__('Account settings'))->url(route('account.edit')),
                'logout' => fn (Action $action): Action => $action->url(route('logout')),
            ])
            ->pages([
                Dashboard::class,
                Organizations::class,
                Users::class,
                Memberships::class,
            ])
            ->widgets([PlatformOverview::class])
            ->navigationItems([
                NavigationItem::make('Queue monitoring')
                    ->label(fn (): string => __('Queue monitoring'))
                    ->icon(Heroicon::OutlinedQueueList)
                    ->url(fn (): string => route('horizon.index'))
                    ->visible(fn (): bool => Route::has('horizon.index'))
                    ->sort(40),
            ])
            ->middleware(['web', DispatchServingFilamentEvent::class])
            ->authMiddleware(['auth', 'verified', AuthorizePanelAccess::class], isPersistent: true);
    }
}
