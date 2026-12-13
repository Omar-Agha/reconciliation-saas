<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\ReconciliationConfigurationResource;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Models\User;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\ConfigurationStatus;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\ConfigurationDetails;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Validation\ValidationException;

final class ConfigurationActions
{
    public static function create(): Action
    {
        return Action::make('create_configuration')->label(__('reconciliation.create_configuration'))
            ->visible(self::canManage(...))->modalSubmitActionLabel(__('reconciliation.create_configuration'))->modalDescription(__('reconciliation.orientation'))
            ->schema([
                self::name(),
                Select::make('purpose')->label(__('reconciliation.purpose'))
                    ->options(Display::options('purposes', ReconciliationPurpose::cases()))->required()->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('left_source', null);
                        $set('right_source', null);
                    }),
                Forms::source(true), Forms::source(false),
                Checkbox::make('independent_confirmation')->label(__('reconciliation.source_confirmation'))->accepted(),
            ])->action(function (array $data, Action $action): void {
                try {
                    $purpose = ReconciliationPurpose::tryFrom((string) $data['purpose'])
                        ?? throw ValidationException::withMessages(['purpose' => __('reconciliation.invalid_purpose')]);
                    $id = app(CustomerAccess::class)->run(fn (User $actor): int => app(ManageConfigurations::class)->createDraft(
                        $actor, (string) $data['name'], $purpose,
                        TransactionDisplay::filterId($data['left_source']) ?? 0, $purpose->leftRole(),
                        TransactionDisplay::filterId($data['right_source']) ?? 0, $purpose->rightRole(),
                        $data['independent_confirmation'] === true,
                    ));
                    $action->redirect(ReconciliationConfigurationResource::getUrl('view', ['record' => $id]));
                } catch (ValidationException $failure) {
                    RunActions::invalid($failure, $action);
                }
            });
    }

    /** @return list<Action> */
    public static function manage(ConfigurationDetails $configuration): array
    {
        $id = $configuration->id;
        $available = Display::available($configuration);
        $policy = $configuration->activePolicy?->policy;

        return [
            self::mutation('rename', $id, true, fn (ManageConfigurations $manage, User $actor, array $data) => $manage->rename($actor, $id, $data['name']))
                ->schema([self::name()])->fillForm(['name' => $configuration->name]),
            self::mutation('publish', $id, $available && $configuration->status !== ConfigurationStatus::Archived,
                fn (ManageConfigurations $manage, User $actor, array $data) => $manage->publishAndActivate($actor, $id, MatchingPolicy::fromInput([
                    'direction_pairs' => array_values($data['direction_pairs']), 'max_forward_days' => (int) $data['max_forward_days'],
                ])))->schema(Forms::policy($configuration))->modalWidth('3xl')->modalSubmitActionLabel(__('reconciliation.publish'))
                ->fillForm(['direction_pairs' => $policy === null ? [] : Display::directions($policy), 'max_forward_days' => $policy->maxForwardDays ?? 0]),
            self::mutation('archive', $id, $configuration->status === ConfigurationStatus::Active,
                fn (ManageConfigurations $manage, User $actor) => $manage->archive($actor, $id))->requiresConfirmation(),
            self::mutation('reactivate', $id, $available && $configuration->status === ConfigurationStatus::Archived,
                fn (ManageConfigurations $manage, User $actor) => $manage->reactivate($actor, $id))->requiresConfirmation(),
        ];
    }

    private static function mutation(string $name, int $id, bool $eligible, Closure $mutate): Action
    {
        return Action::make($name)->label(__('reconciliation.'.$name))
            ->visible(fn (): bool => $eligible && self::canManage())->color('gray')
            ->action(function (array $data, Action $action) use ($id, $mutate): void {
                try {
                    app(CustomerAccess::class)->run(fn (User $actor) => $mutate(app(ManageConfigurations::class), $actor, $data));
                    $action->redirect(ReconciliationConfigurationResource::getUrl('view', ['record' => $id]));
                } catch (ValidationException $failure) {
                    RunActions::invalid($failure, $action);
                }
            });
    }

    private static function name(): TextInput
    {
        return TextInput::make('name')->label(__('reconciliation.name'))->required()->maxLength(120);
    }

    private static function canManage(): bool
    {
        return app(CustomerAccess::class)->allows(OrganizationPermission::ManageReconciliationRules);
    }
}
