<?php

declare(strict_types=1);

namespace App\Filament\Customer\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Models\User;
use App\Modules\Tenancy\Actions\UpdateOrganization;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\TenantContext;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/** @property-read Schema $form */
class OrganizationSettings extends Page
{
    protected static ?string $slug = 'settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.customer.organization-settings';

    /** @var array{name?: string} */
    public array $data = [];

    public static function canAccess(): bool
    {
        return app(CustomerAccess::class)->allows(OrganizationPermission::ManageOrganization);
    }

    public static function getNavigationGroup(): string
    {
        return __('Organization');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Organization settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Organization settings');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->form->fill(app(CustomerAccess::class)->run(
            fn (User $actor, TenantContext $context): array => ['name' => $context->organization()->name],
        ));
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            TextInput::make('name')->label(__('Organization name'))->required()->maxLength(120),
        ]);
    }

    public function save(UpdateOrganization $update): void
    {
        abort_unless(static::canAccess(), 403);

        $data = $this->form->getState();

        app(CustomerAccess::class)->run(fn (User $actor) => $update->execute($actor, $data['name']));

        Notification::make()->title(__('Organization settings saved'))->success()->send();
        $this->redirect(static::getUrl());
    }
}
