<?php

declare(strict_types=1);

namespace App\Filament\Customer\Pages;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\Tenancy\RegisterTenant;

class RedirectToOnboarding extends RegisterTenant
{
    public static function getLabel(): string
    {
        return __('Create organization');
    }

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->hasVerifiedEmail();
    }

    public function mount(): void
    {
        abort_unless(static::canView(), 403);

        $this->redirectRoute('organizations.create');
    }

    public function register(): void
    {
        $this->mount();
    }
}
