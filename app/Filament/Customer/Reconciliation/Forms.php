<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Reconciliation\ConfigurationStatus;
use App\Modules\Reconciliation\Policy\DirectionPair;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\CustomerReconciliation;
use App\Modules\Transactions\Money\CurrencyCatalog;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Str;

final class Forms
{
    public static function source(bool $left): Select
    {
        $field = $left ? 'left_source' : 'right_source';
        $other = $left ? 'right_source' : 'left_source';

        return Select::make($field)->label(fn (Get $get): string => ($purpose = self::purpose($get)) === null
            ? __('reconciliation.'.$field) : ($left ? $purpose->leftRole() : $purpose->rightRole())->label())
            ->required()->searchable()->live()->disabled(fn (Get $get): bool => self::purpose($get) === null)
            ->getSearchResultsUsing(fn (Get $get, string $search): array => app(CustomerAccess::class)->run(
                function (User $actor) use ($get, $left, $other, $search): array {
                    $purpose = self::purpose($get);
                    if ($purpose === null) {
                        return [];
                    }

                    return app(CustomerReconciliation::class)->sources($actor, $left ? $purpose->leftRole() : $purpose->rightRole())
                        ->when(TransactionDisplay::filterId($get($other)), fn ($query, int $id) => $query->where('id', '<>', $id))
                        ->where('name', 'ilike', CustomerReconciliation::namePattern($search))->orderBy('name')->orderBy('id')->limit(25)
                        ->pluck('name', 'id')->all();
                },
            ))
            ->getOptionLabelUsing(fn (Get $get, mixed $value): ?string => app(CustomerAccess::class)->run(
                function (User $actor) use ($get, $left, $value): ?string {
                    $purpose = self::purpose($get);
                    $id = TransactionDisplay::filterId($value);
                    if ($purpose === null || $id === null) {
                        return null;
                    }

                    $source = app(CustomerReconciliation::class)->sources($actor, $left ? $purpose->leftRole() : $purpose->rightRole())->find($id);

                    return $source instanceof DataSource ? $source->name : null;
                },
            ));
    }

    public static function configuration(bool $active = false): Select
    {
        return Select::make('configuration_id')->label(__('reconciliation.configuration'))->required()->searchable()
            ->getSearchResultsUsing(fn (string $search): array => app(CustomerAccess::class)->run(
                fn (User $actor): array => app(CustomerReconciliation::class)->configurations($actor)
                    ->when($active, fn ($query) => $query->where('status', ConfigurationStatus::Active->value)
                        ->whereHas('leftSource', fn ($query) => $query->whereNull('archived_at'))
                        ->whereHas('rightSource', fn ($query) => $query->whereNull('archived_at')))
                    ->where('name', 'ilike', CustomerReconciliation::namePattern($search))->orderBy('name')->orderBy('id')->limit(25)
                    ->pluck('name', 'id')->all(),
            ))
            ->getOptionLabelUsing(fn (mixed $value): ?string => app(CustomerAccess::class)->run(
                fn (User $actor): ?string => app(CustomerReconciliation::class)->configurations($actor)
                    ->whereKey(TransactionDisplay::filterId($value) ?? 0)->value('name'),
            ));
    }

    /** @return list<Component> */
    public static function policy(): array
    {
        return [
            CheckboxList::make('direction_pairs')->label(__('reconciliation.directions'))
                ->options(Display::options('direction', DirectionPair::cases()))->required(),
            Select::make('max_forward_days')->label(__('reconciliation.forward_delay'))->options([
                0 => __('reconciliation.same_day'),
                1 => __('reconciliation.days', ['count' => 1]),
                2 => __('reconciliation.days', ['count' => 2]),
                3 => __('reconciliation.days', ['count' => 3]),
            ])->required()->default(0),
        ];
    }

    /** @return list<Component> */
    public static function admission(bool $selectConfiguration): array
    {
        $codes = app(CurrencyCatalog::class)->supportedCodes();

        return [
            ...($selectConfiguration ? [self::configuration(active: true)] : []),
            Hidden::make('request_uuid')->default(fn (): string => (string) Str::uuid())->rules(['required', 'uuid']),
            DatePicker::make('left_from')->label(__('reconciliation.left_from'))->required(),
            DatePicker::make('left_through')->label(__('reconciliation.left_through'))->required(),
            Toggle::make('independent')->label(__('reconciliation.independent_periods'))->live(),
            DatePicker::make('right_from')->label(__('reconciliation.right_from'))->visible(fn (Get $get): bool => (bool) $get('independent'))->required(),
            DatePicker::make('right_through')->label(__('reconciliation.right_through'))->visible(fn (Get $get): bool => (bool) $get('independent'))->required(),
            Select::make('currency_code')->label(__('reconciliation.currency'))->searchable()->options(array_combine($codes, $codes)),
        ];
    }

    private static function purpose(Get $get): ?ReconciliationPurpose
    {
        $value = $get('purpose');

        return is_string($value) ? ReconciliationPurpose::tryFrom($value) : null;
    }
}
