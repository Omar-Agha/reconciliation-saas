<?php

declare(strict_types=1);

namespace App\Filament\Customer\Transactions;

use App\Filament\Customer\CustomerAccess;
use App\Models\User;
use App\Modules\Transactions\Actions\RegisterTransactionSourceContract;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Normalization\SourceIdentityBasis;
use App\Modules\Transactions\Queries\CustomerSourceIdentity;
use App\Modules\Transactions\Queries\SourceIdentityDetails;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use InvalidArgumentException;

final class SourceIdentityAction
{
    public static function details(int $sourceId): SourceIdentityDetails
    {
        return app(CustomerAccess::class)->run(fn (User $actor): SourceIdentityDetails => app(CustomerSourceIdentity::class)->find($actor, $sourceId));
    }

    public static function make(int $sourceId): Action
    {
        $stable = fn (Get $get): bool => $get('mode') === TransactionIdentityMode::StableExternal->value;

        return Action::make('registerIdentity')->label(__('transactions.register'))
            ->authorize(fn (): bool => self::details($sourceId)->canRegister)
            ->modalDescription(__('transactions.immutable'))->modalSubmitActionLabel(__('transactions.register'))
            ->schema([
                Radio::make('mode')->label(__('transactions.identity_mode'))->options(TransactionDisplay::identities())
                    ->descriptions([
                        'row_only' => __('transactions.row_choice').' '.__('transactions.row_example'),
                        'stable_external' => __('transactions.stable_choice').' '.__('transactions.stable_example'),
                    ])
                    ->required()->in(array_keys(TransactionDisplay::identities()))->live(),
                TextInput::make('namespace')->label(__('transactions.namespace'))->helperText(__('transactions.namespace_example'))->required($stable)->visible($stable)->maxLength(600),
                TextInput::make('identifier_meaning')->label(__('transactions.identifier_meaning'))->helperText(__('transactions.identifier_meaning_example'))->required($stable)->visible($stable)->maxLength(600),
                TextInput::make('lifetime')->label(__('transactions.lifetime'))->helperText(__('transactions.lifetime_example'))->required($stable)->visible($stable)->maxLength(600),
                Checkbox::make('confirm')->label(__('transactions.confirm_contract'))->accepted(),
            ])
            ->action(function (array $data, Action $action) use ($sourceId): void {
                try {
                    $mode = TransactionIdentityMode::from($data['mode']);
                    $basis = $mode === TransactionIdentityMode::StableExternal
                        ? new SourceIdentityBasis($data['namespace'], $data['identifier_meaning'], $data['lifetime'])
                        : null;
                    app(CustomerAccess::class)->run(fn (User $actor) => app(RegisterTransactionSourceContract::class)->execute($actor, $sourceId, $mode, $basis));
                } catch (InvalidArgumentException $exception) {
                    Notification::make()->danger()->title(__('transactions.basis_error'))->send();
                    $action->halt();
                } catch (DomainException|NormalizationStorageException $exception) {
                    Notification::make()->danger()->title(__('transactions.register_error'))->send();
                    $action->halt();
                }
                Notification::make()->success()->title(__('transactions.registered'))->send();
            });
    }
}
