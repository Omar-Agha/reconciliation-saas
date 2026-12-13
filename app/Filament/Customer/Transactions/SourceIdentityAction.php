<?php

declare(strict_types=1);

namespace App\Filament\Customer\Transactions;

use App\Filament\Customer\CustomerAccess;
use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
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
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;

final class SourceIdentityAction
{
    public const string CONFIRMED_ASSURANCE = 'Each transaction has a unique ID. The ID stays the same across exports and is never reused for a different transaction.';

    public static function details(int $sourceId): SourceIdentityDetails
    {
        return app(CustomerAccess::class)->run(fn (User $actor): SourceIdentityDetails => app(CustomerSourceIdentity::class)->find($actor, $sourceId));
    }

    public static function make(?int $sourceId = null, bool $mayRegisterFromTable = false): Action
    {
        $stable = fn (Get $get): bool => $get('mode') === TransactionIdentityMode::StableExternal->value;

        return Action::make('registerIdentity')->label(__('transactions.register'))->icon(Heroicon::OutlinedIdentification)
            ->authorize(fn (): bool => $sourceId === null ? $mayRegisterFromTable : self::details($sourceId)->canRegister)
            ->visible(fn (?DataSource $record): bool => $sourceId !== null
                || ($record?->isActive() === true && $record->getAttribute('transaction_identity_mode') === null))
            ->modalDescription(__('transactions.immutable'))->modalSubmitActionLabel(__('transactions.register'))
            ->mountUsing(function (Schema $schema, ?DataSource $record) use ($sourceId): void {
                $identity = self::details($sourceId ?? $record->id ?? abort(404));
                abort_unless($identity->canRegister, 403);
                $schema->fill(['namespace' => $identity->issuerSuggestion]);
            })
            ->schema([
                Radio::make('mode')->label(__('transactions.transaction_identity'))->options([
                    'stable_external' => __('transactions.stable_registration_choice'),
                    'row_only' => __('transactions.row_registration_choice'),
                ])->descriptions([
                    'row_only' => __('transactions.row_registration_description'),
                    'stable_external' => __('transactions.stable_registration_description'),
                ])->required()->in(array_keys(TransactionDisplay::identities()))->live(),
                TextInput::make('namespace')->label(__('transactions.issuer'))->helperText(__('transactions.issuer_help'))
                    ->required($stable)->visible($stable)->maxLength(600),
                TextInput::make('identifier_meaning')->label(__('transactions.identifier_meaning'))->helperText(__('transactions.identifier_meaning_example'))
                    ->required($stable)->visible($stable)->maxLength(600),
                Checkbox::make('unique_ids')->label(__('transactions.confirm_unique_ids'))->visible($stable)->accepted($stable),
                Checkbox::make('persistent_ids')->label(__('transactions.confirm_persistent_ids'))->visible($stable)->accepted($stable),
                Checkbox::make('non_reused_ids')->label(__('transactions.confirm_non_reused_ids'))->visible($stable)->accepted($stable),
                Checkbox::make('confirm')->label(__('transactions.confirm_contract'))->accepted(),
            ])
            ->action(function (array $data, Action $action, ?DataSource $record) use ($sourceId): void {
                $id = $sourceId ?? $record->id ?? abort(404);
                try {
                    $mode = TransactionIdentityMode::from($data['mode']);
                    $basis = $mode === TransactionIdentityMode::StableExternal
                        ? new SourceIdentityBasis($data['namespace'], $data['identifier_meaning'], self::CONFIRMED_ASSURANCE)
                        : null;
                    app(CustomerAccess::class)->run(fn (User $actor) => app(RegisterTransactionSourceContract::class)->execute($actor, $id, $mode, $basis));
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
