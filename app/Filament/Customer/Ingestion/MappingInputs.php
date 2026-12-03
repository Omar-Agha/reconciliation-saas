<?php

declare(strict_types=1);

namespace App\Filament\Customer\Ingestion;

use App\Filament\Customer\Resources\ImportBatchResource;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Validation\FinancialDates;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

final class MappingInputs
{
    /** @return array<string,string> */
    public static function fields(): array
    {
        return [
            'transaction_date' => __('Transaction date'), 'amount' => __('Amount'), 'currency' => __('Currency'),
            'direction' => __('Direction'), 'debit' => __('Debit amount'), 'credit' => __('Credit amount'),
            'external_id' => __('External ID'), 'reference' => __('Transaction reference'), 'description' => __('Description'),
            'settlement_reference' => __('Settlement reference'), 'gross' => __('Gross amount'), 'fee' => __('Fee'), 'net' => __('Net amount'),
        ];
    }

    /** @return list<Section> */
    public static function schema(ImportBatch $batch, bool $showHeaders): array
    {
        $columns = self::columns($batch, $showHeaders);
        $field = static fn (string $name): Select => Select::make('bindings.'.$name)->label(self::fields()[$name])
            ->options($columns)->native(false)->searchable();
        $paired = static fn (Get $get): bool => $get('settings.amount_mode') === 'paired';
        $direction = static fn (Get $get): bool => ! $paired($get) &&
            ($get('settings.amount_mode') === 'unsigned' || filled($get('bindings.direction')));
        $fixedCurrency = static fn (Get $get): bool => $get('currency_mode') === 'fixed';
        $local = static fn (Get $get): bool => FinancialDates::usesLocalTimezone((string) $get('settings.date_format'));

        return [
            Section::make(__('Required financial fields'))->columns(2)->schema([
                Select::make('settings.amount_mode')->label(__('Amount convention'))->options([
                    'signed' => __('Signed amount'), 'unsigned' => __('Unsigned amount with direction'), 'paired' => __('Paired debit and credit'),
                ])->default('signed')->required()->live(),
                $field('transaction_date')->required(),
                $field('amount')->required()->hidden($paired),
                $field('debit')->required()->visible($paired),
                $field('credit')->required()->visible($paired),
                Select::make('settings.pair_policy')->label(__('Paired amount rule'))->options([
                    'one_populated' => __('Exactly one side populated'), 'one_nonzero' => __('Exactly one nonzero side'),
                ])->visible($paired)->required(),
                Select::make('settings.positive_direction')->label(__('Positive amounts indicate'))->options([
                    'credit' => __('Credit'), 'debit' => __('Debit'),
                ])->visible(fn (Get $get): bool => $get('settings.amount_mode') === 'signed')->required(),
                $field('direction')->hidden($paired)->live()->required(fn (Get $get): bool => $get('settings.amount_mode') === 'unsigned'),
                TextInput::make('settings.debit_code')->label(__('Debit code'))->required()->maxLength(32)->visible($direction),
                TextInput::make('settings.credit_code')->label(__('Credit code'))->required()->maxLength(32)->visible($direction),
                Select::make('currency_mode')->label(__('Currency comes from'))->options([
                    'mapped' => __('A column in this file'), 'fixed' => __('A fixed currency'), 'source' => __('The source default'),
                ])->default('mapped')->required()->live(),
                $field('currency')->required()->visible(fn (Get $get): bool => $get('currency_mode') === 'mapped'),
                TextInput::make('settings.currency')->label(__('Fixed currency code'))->maxLength(3)->required()->visible($fixedCurrency),
            ]),
            Section::make(__('Date and number formats'))->columns(2)->schema([
                Select::make('settings.date_format')->label(__('Date format'))->options(FinancialDates::formatOptions(isset($batch->parser_metadata['date_system'])))
                    ->default('Y-m-d')->required()->live()->native(false),
                Select::make('settings.timezone')->label(__('Local timestamp timezone'))->options(['source' => __('Use the source timezone')]
                    + array_combine(timezone_identifiers_list(), timezone_identifiers_list()))->native(false)->searchable()->visible($local)->required(),
                Select::make('settings.decimal_separator')->label(__('Decimal separator'))->options(['.' => __('Period (.)'), ',' => __('Comma (,)')])->default('.')->required(),
                Select::make('settings.grouping_separator')->label(__('Thousands separator'))->options([
                    ',' => __('Comma (,)'), '.' => __('Period (.)'), 'space' => __('Space'), 'nbsp' => __('Non-breaking space'),
                    'nnbsp' => __('Narrow non-breaking space'), "'" => __('Apostrophe'),
                ])->placeholder(__('No thousands separator')),
            ]),
            Section::make(__('Optional fields'))->description(__('Mapped formulas and spreadsheet errors block validation, including in optional fields.'))
                ->columns(2)->collapsible()->collapsed()->schema([
                    $field('external_id')->live(),
                    Toggle::make('settings.stable_external_id')->label(__('External IDs must be unique within the file'))
                        ->visible(fn (Get $get): bool => filled($get('bindings.external_id'))),
                    ...array_map($field, ['reference', 'description', 'settlement_reference', 'gross', 'fee', 'net']),
                ]),
        ];
    }

    /** @param array<string,mixed>|null $configuration @return array<string,mixed> */
    public static function formState(?array $configuration): array
    {
        $state = $configuration ?? [
            'bindings' => [],
            'settings' => ['amount_mode' => 'signed', 'date_format' => 'Y-m-d', 'decimal_separator' => '.'],
        ];
        $settings = $state['settings'];
        $currency = $settings['currency'] ?? null;
        $settings['grouping_separator'] = match ($settings['grouping_separator'] ?? null) {
            ' ' => 'space', "\u{00a0}" => 'nbsp', "\u{202f}" => 'nnbsp',
            default => $settings['grouping_separator'] ?? null,
        };

        return ['bindings' => $state['bindings'], 'settings' => $settings,
            'currency_mode' => $currency === 'source' ? 'source' : ($currency === null ? 'mapped' : 'fixed')];
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    public static function configuration(array $data): array
    {
        $bindings = [];
        foreach ($data['bindings'] ?? [] as $field => $position) {
            if ($position !== null && $position !== '') {
                $bindings[$field] = (int) $position;
            }
        }
        $settings = array_filter($data['settings'] ?? [], fn ($value): bool => $value !== null && $value !== '');
        if (isset($settings['grouping_separator'])) {
            $settings['grouping_separator'] = match ($settings['grouping_separator']) {
                'space' => ' ', 'nbsp' => "\u{00a0}", 'nnbsp' => "\u{202f}",
                default => $settings['grouping_separator'],
            };
        }
        if (($data['currency_mode'] ?? null) === 'source') {
            $settings['currency'] = 'source';
        }
        if (($data['currency_mode'] ?? null) === 'fixed' && isset($settings['currency'])) {
            $settings['currency'] = strtoupper($settings['currency']);
        }

        return ['bindings' => $bindings, 'settings' => $settings];
    }

    /** @return array<int,string> */
    private static function columns(ImportBatch $batch, bool $showHeaders): array
    {
        $showHeaders = $showHeaders && ImportBatchResource::can('download', $batch);
        $headers = $showHeaders ? array_column($batch->parser_metadata['header']['cells'] ?? [], 'value', 'column') : [];
        $options = [];
        $width = $batch->parser_metadata['column_count'] ?? 0;
        for ($position = 1; $position <= $width; $position++) {
            $label = $headers[$position] ?? null;
            $options[$position] = __('Column :position', ['position' => $position]);
            if ($showHeaders) {
                $options[$position] .= ' · '.($label === null || $label === '' ? __('Empty header') : mb_strimwidth($label, 0, 100, '…'));
            }
        }

        return $options;
    }
}
