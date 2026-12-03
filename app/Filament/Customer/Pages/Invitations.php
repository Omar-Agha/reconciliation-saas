<?php

declare(strict_types=1);

namespace App\Filament\Customer\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Models\User;
use App\Modules\Tenancy\Actions\InviteOrganizationMember;
use App\Modules\Tenancy\Actions\RevokeOrganizationInvitation;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\OrganizationInvitation;
use App\Modules\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class Invitations extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?int $navigationSort = 20;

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
        return __('Invitations');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Invitations');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                abort_unless(static::canAccess(), 403);

                return app(CustomerAccess::class)->run(
                    fn (User $actor, TenantContext $context): Builder => OrganizationInvitation::query()
                        ->where('organization_id', $context->organizationId()),
                );
            })
            ->columns([
                TextColumn::make('email')->label(__('Email address'))->searchable(),
                TextColumn::make('role')->label(__('Role'))->formatStateUsing(fn (OrganizationRole $state): string => $state->label())->badge(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->state(fn (OrganizationInvitation $record): string => match (true) {
                        $record->accepted_at !== null => __('Accepted'),
                        $record->revoked_at !== null => __('Revoked'),
                        ! $record->expires_at->isFuture() => __('Expired'),
                        default => __('Pending'),
                    })
                    ->badge(),
                TextColumn::make('expires_at')->label(__('Expires at'))->dateTime()->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading(__('No invitations yet'))
            ->emptyStateDescription(__('Invite a teammate by email to give them access to this organization.'))
            ->recordActions([
                Action::make('revoke')
                    ->label(__('Revoke invitation'))
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->visible(fn (OrganizationInvitation $record): bool => $record->isPending())
                    ->requiresConfirmation()
                    ->modalDescription(__('This invitation link will stop working.'))
                    ->modalSubmitActionLabel(__('Revoke invitation'))
                    ->action(function (OrganizationInvitation $record, RevokeOrganizationInvitation $revoke): void {
                        app(CustomerAccess::class)->run(fn (User $actor) => $revoke->execute($actor, (int) $record->getKey()));

                        Notification::make()->title(__('Invitation revoked'))->success()->send();
                    }),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('invite')
                ->label(__('Invite teammate'))
                ->icon(Heroicon::OutlinedPlus)
                ->schema([
                    TextInput::make('email')->label(__('Email address'))->email()->required()->maxLength(254),
                    Select::make('role')->label(__('Role'))->options(fn (): array => app(CustomerAccess::class)->assignableRoles())->required(),
                ])
                ->action(function (Action $action, array $data, InviteOrganizationMember $invite): void {
                    try {
                        app(CustomerAccess::class)->run(fn (User $actor) => $invite->execute(
                            $actor,
                            $data['email'],
                            OrganizationRole::from($data['role']),
                        ));
                    } catch (ValidationException $exception) {
                        Notification::make()->title($exception->validator->errors()->first())->danger()->send();
                        $action->halt();
                    }

                    Notification::make()->title(__('Invitation saved'))->success()->send();
                }),
        ];
    }
}
