<?php

declare(strict_types=1);

namespace App\Filament\Customer\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Models\User;
use App\Modules\Tenancy\Actions\ChangeOrganizationMemberRole;
use App\Modules\Tenancy\Actions\RemoveOrganizationMember;
use App\Modules\Tenancy\Actions\TransferOrganizationOwnership;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

class Team extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.table-page';

    public static function canAccess(): bool
    {
        return app(CustomerAccess::class)->allows(OrganizationPermission::ManageMembers);
    }

    public static function getNavigationGroup(): string
    {
        return __('Organization');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Team');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Team');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                abort_unless(static::canAccess(), 403);

                return app(CustomerAccess::class)->run(
                    fn (User $actor, TenantContext $context): Builder => OrganizationMembership::query()
                        ->where('organization_id', $context->organizationId())
                        ->with('user'),
                );
            })
            ->columns([
                TextColumn::make('user.name')->label(__('Name'))->searchable(),
                TextColumn::make('user.email')->label(__('Email address'))->searchable(),
                TextColumn::make('role')->label(__('Role'))->formatStateUsing(fn (OrganizationRole $state): string => $state->label())->badge(),
            ])
            ->defaultSort('id')
            ->emptyStateHeading(__('No team members'))
            ->recordActions([
                $this->changeRoleAction(),
                $this->transferOwnershipAction(),
                $this->removeMemberAction(),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('invitations')->label(__('Manage invitations'))->url(Invitations::getUrl()),
        ];
    }

    private function changeRoleAction(): Action
    {
        return Action::make('changeRole')
            ->label(__('Change role'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (OrganizationMembership $record): bool => $record->role !== OrganizationRole::Owner)
            ->fillForm(fn (OrganizationMembership $record): array => ['role' => $record->role->value])
            ->schema([
                Select::make('role')->label(__('Role'))->options(fn (): array => app(CustomerAccess::class)->assignableRoles())->required(),
            ])
            ->action(function (array $data, OrganizationMembership $record, ChangeOrganizationMemberRole $change): void {
                $role = OrganizationRole::from($data['role']);

                app(CustomerAccess::class)->run(fn (User $actor) => $change->execute(
                    $actor,
                    (int) $record->getKey(),
                    $role,
                ));

                Notification::make()->title(__('Member role updated'))->success()->send();

                if ($record->user_id === (int) auth()->id() && ! $role->allows(OrganizationPermission::ManageMembers)) {
                    $this->redirect(Dashboard::getUrl());
                }
            });
    }

    private function transferOwnershipAction(): Action
    {
        return Action::make('transferOwnership')
            ->label(__('Transfer ownership'))
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->visible(fn (OrganizationMembership $record): bool => $record->role !== OrganizationRole::Owner
                && app(CustomerAccess::class)->allows(OrganizationPermission::TransferOwnership))
            ->requiresConfirmation()
            ->modalDescription(__('This member will become the owner. You will remain an administrator.'))
            ->modalSubmitActionLabel(__('Transfer ownership'))
            ->action(function (OrganizationMembership $record, TransferOrganizationOwnership $transfer): void {
                app(CustomerAccess::class)->run(fn (User $actor) => $transfer->execute($actor, (int) $record->getKey()));

                Notification::make()->title(__('Ownership transferred'))->success()->send();
            });
    }

    private function removeMemberAction(): Action
    {
        return Action::make('remove')
            ->label(__('Remove member'))
            ->icon(Heroicon::OutlinedUserMinus)
            ->color('danger')
            ->visible(fn (OrganizationMembership $record): bool => $record->role !== OrganizationRole::Owner)
            ->requiresConfirmation()
            ->modalDescription(__('This member will lose access to this organization.'))
            ->modalSubmitActionLabel(__('Remove member'))
            ->action(function (OrganizationMembership $record, RemoveOrganizationMember $remove): void {
                app(CustomerAccess::class)->run(fn (User $actor) => $remove->execute($actor, (int) $record->getKey()));

                Notification::make()->title(__('Member removed'))->success()->send();

                if ($record->user_id === (int) auth()->id()) {
                    $this->redirectRoute('filament.customer.tenant');
                }
            });
    }
}
