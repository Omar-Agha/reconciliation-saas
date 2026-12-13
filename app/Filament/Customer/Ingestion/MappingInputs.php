<?php

declare(strict_types=1);

namespace App\Filament\Customer\Ingestion;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\DataSourceResource;
use App\Filament\Customer\Resources\ImportBatchResource;
use App\Models\User;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Queries\DateColumnSuggestion;
use App\Modules\Ingestion\Validation\FinancialDates;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Queries\CustomerSourceIdentity;
use App\Modules\Transactions\Queries\SourceIdentityDetails;
use DateTimeImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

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
        if (! ImportBatchResource::can('validateImport', $batch)) {
            return [];
        }

        $columns = self::columns($batch, $showHeaders);
        $field = static fn (string $name): Select => Select::make('bindings.'.$name)->label(self::fields()[$name])
            ->options($columns)->native(false)->searchable();
        $paired = static fn (Get $get): bool => $get('settings.amount_mode') === 'paired';
        $signed = static fn (Get $get): bool => $get('settings.amount_mode') === 'signed';
        $direction = static fn (Get $get): bool => $get('settings.amount_mode') === 'unsigned' || ($signed($get) && $get('verify_direction'));
        $identity = app(CustomerAccess::class)->run(fn (User $actor): SourceIdentityDetails => app(CustomerSourceIdentity::class)
            ->forMapping($actor, $batch->data_source_id));
        $fixedCurrency = static fn (Get $get): bool => $get('currency_mode') === 'fixed';
        $local = static fn (Get $get): bool => FinancialDates::usesLocalTimezone((string) $get('settings.date_format'));
        $optionalHelp = [
            'external_id' => __('Optional ID assigned to one transaction by the source system. Use a text column to preserve details such as leading zeros.'),
            'settlement_reference' => __('Reference shared by transactions in the same payout or settlement batch.'),
            'gross' => __('Amount before fees or deductions, as supplied by the source.'),
            'fee' => __('Fee recorded by the source. Mapping this field preserves it separately.'),
            'net' => __('Amount after fees or deductions, as supplied by the source.'),
        ];

        return [
            Section::make(__('Required financial fields'))->columns(2)->schema([
                Select::make('settings.amount_mode')->label(__('Amount convention'))->options(IngestionDisplay::amountModes())
                    ->default('signed')->required()->live()->helperText(self::amountHelp(...))
                    ->afterStateUpdated(static function (Set $set, ?string $state, ?string $old): void {
                        if ($state === $old) {
                            return;
                        }

                        $set('verify_direction', false);
                        $inactive = match ($state) {
                            'paired' => ['bindings.amount', 'bindings.direction', 'settings.debit_code', 'settings.credit_code', 'settings.positive_direction'],
                            'unsigned' => ['bindings.debit', 'bindings.credit', 'settings.pair_policy', 'settings.positive_direction'],
                            default => ['bindings.debit', 'bindings.credit', 'settings.pair_policy', 'bindings.direction',
                                'settings.debit_code', 'settings.credit_code'],
                        };
                        foreach ($inactive as $path) {
                            $set($path, null);
                        }
                    }),
                $field('transaction_date')->required()->live()
                    ->afterStateUpdated(static function (Get $get, Set $set, int|string|null $state, int|string|null $old) use ($batch): void {
                        if ((string) $state === (string) $old) {
                            return;
                        }
                        $suggestion = filled($state) ? app(CustomerAccess::class)->run(
                            fn (User $actor): ?array => app(DateColumnSuggestion::class)->find($actor, $batch->id, (int) $state),
                        ) : null;
                        $set('date_suggestion', $suggestion);
                        if (! $get('date_format_explicit')) {
                            $set('settings.date_format', $suggestion['format'] ?? null);
                        }
                    }),
                $field('amount')->required()->hidden($paired),
                $field('debit')->required()->visible($paired),
                $field('credit')->required()->visible($paired),
                Select::make('settings.pair_policy')->label(__('Paired amount rule'))->options(IngestionDisplay::pairPolicies())
                    ->visible($paired)->required(),
                Select::make('settings.positive_direction')->label(__('Positive amounts indicate'))->options([
                    'credit' => __('Credit'), 'debit' => __('Debit'),
                ])->visible($signed)->required()->live(),
                Toggle::make('verify_direction')->label(__('ingestion.verify_direction'))
                    ->helperText(__('ingestion.verify_direction_help'))->visible($signed)->default(false)->live()
                    ->afterStateUpdated(static function (Set $set, bool $state): void {
                        if (! $state) {
                            $set('bindings.direction', null);
                            $set('settings.debit_code', null);
                            $set('settings.credit_code', null);
                        }
                    }),
                $field('direction')->label(fn (Get $get): string => $signed($get) ? __('ingestion.direction_check') : __('Direction'))
                    ->visible($direction)->live()->required()
                    ->helperText(fn (Get $get): ?string => $signed($get) ? null : __('This column supplies the debit or credit code for each amount.'))
                    ->afterStateUpdated(static function (Set $set, mixed $state): void {
                        if (blank($state)) {
                            $set('settings.debit_code', null);
                            $set('settings.credit_code', null);
                        }
                    }),
                TextInput::make('settings.debit_code')->label(__('Debit code'))->required()->maxLength(32)->visible($direction)->live(onBlur: true),
                TextInput::make('settings.credit_code')->label(__('Credit code'))->required()->maxLength(32)->visible($direction)->live(onBlur: true),
                Select::make('currency_mode')->label(__('Currency comes from'))->options([
                    'mapped' => __('A column in this file'), 'fixed' => __('A fixed currency'), 'source' => __('The source default'),
                ])->default('mapped')->required()->live(),
                $field('currency')->required()->visible(fn (Get $get): bool => $get('currency_mode') === 'mapped'),
                TextInput::make('settings.currency')->label(__('Fixed currency code'))->maxLength(3)->required()->visible($fixedCurrency),
            ]),
            Section::make(__('Date and number formats'))->columns(2)->schema([
                Select::make('settings.date_format')->label(__('Date format'))->options(self::dateOptions($batch))
                    ->default('Y-m-d')->required()->live()->native(false)->helperText(self::dateHelp(...))
                    ->afterStateUpdated(static fn (Set $set) => $set('date_format_explicit', true)),
                Hidden::make('date_suggestion')->dehydrated(false),
                Hidden::make('date_format_explicit')->default(false)->dehydrated(false),
                Select::make('settings.timezone')->label(__('Local timestamp timezone'))->options(['source' => __('Use the source timezone')]
                    + array_combine(timezone_identifiers_list(), timezone_identifiers_list()))->native(false)->searchable()->visible($local)->required(),
                Select::make('settings.decimal_separator')->label(__('Decimal separator'))->options(['.' => __('Period (.)'), ',' => __('Comma (,)')])->default('.')->required()->live()
                    ->helperText(__('Separates the whole and fractional parts of text amounts. For example, 150.25 uses a period and 150,25 uses a comma.')),
                Select::make('settings.grouping_separator')->label(__('Thousands separator'))->options([
                    ',' => __('Comma (,)'), '.' => __('Period (.)'), 'space' => __('Space'), 'nbsp' => __('Non-breaking space'),
                    'nnbsp' => __('Narrow non-breaking space'), "'" => __('Apostrophe'),
                ])->placeholder(__('No thousands separator'))
                    ->helperText(__('Choose the grouping character used in text amounts, such as the comma in 1,234.56 or the period in 1.234,56. Use a different character from the decimal separator.')),
            ]),
            Section::make(__('ingestion.identity_and_matching'))->columns(2)->schema([
                Text::make(self::identityGuidance($identity))->columnSpanFull(),
                ...($identity->canRegister ? [
                    Actions::make([
                        Action::make('configureSourceIdentity')->label(__('ingestion.configure_identity'))
                            ->url(DataSourceResource::getUrl('view', ['record' => $identity->sourceId])),
                    ])->columnSpanFull(),
                ] : []),
                $field('external_id')->label($identity->mode === TransactionIdentityMode::StableExternal
                    ? __('ingestion.external_id_normalization_label') : self::fields()['external_id'])->helperText($identity->mode === TransactionIdentityMode::StableExternal
                    ? __('ingestion.external_id_format_help') : $optionalHelp['external_id'])->live()
                    ->afterStateUpdated(static function (Set $set, int|string|null $state, int|string|null $old): void {
                        if ((string) $state !== (string) $old) {
                            $set('settings.stable_external_id', false);
                        }
                    }),
                $field('reference')->helperText(__('ingestion.reference_automatic_help')),
                Toggle::make('settings.stable_external_id')->label(__('External IDs must be unique within the file'))
                    ->helperText(__('Enable only if the source assigns each transaction its own persistent ID. Repeated nonempty IDs in this file will block validation.'))
                    ->visible(fn (Get $get): bool => filled($get('bindings.external_id')))->live(),
                Text::make(fn (Get $get): string => filled($get('bindings.external_id'))
                    ? __('ingestion.normalization_assertion_needed')
                    : __('ingestion.normalization_external_id_needed'))
                    ->visible(fn (Get $get): bool => $identity->mode === TransactionIdentityMode::StableExternal
                        && (! filled($get('bindings.external_id')) || ! $get('settings.stable_external_id')))
                    ->columnSpanFull(),
            ]),
            Section::make(__('ingestion.additional_financial'))->description(__('Mapped formulas and spreadsheet errors block validation, including in optional fields.'))
                ->columns(2)->collapsible()->collapsed()->schema(
                    array_map(fn (string $name): Select => $field($name)->helperText($optionalHelp[$name] ?? null),
                        ['description', 'settlement_reference', 'gross', 'fee', 'net']),
                ),
        ];
    }

    private static function identityGuidance(SourceIdentityDetails $identity): string
    {
        return match ($identity->mode) {
            TransactionIdentityMode::StableExternal => $identity->mappingIdentifierMeaning === null
                ? __('ingestion.mapping_stable_identity')
                : __('ingestion.mapping_stable_meaning', ['meaning' => $identity->mappingIdentifierMeaning]),
            TransactionIdentityMode::RowOnly => __('ingestion.mapping_row_identity'),
            null => __('ingestion.mapping_missing_identity'),
        };
    }

    private static function amountHelp(Get $get): string
    {
        $comma = $get('settings.decimal_separator') === ',';
        $credit = $comma ? '150,25' : '150.25';
        $debit = $comma ? '50,00' : '50.00';

        return match ($get('settings.amount_mode')) {
            'unsigned' => __('Amounts have no minus sign. The direction column supplies the direction code. For example, :credit with :credit_code is credit and :debit with :debit_code is debit.', [
                'credit' => $credit, 'debit' => $debit, 'credit_code' => $get('settings.credit_code') ?: 'CRE', 'debit_code' => $get('settings.debit_code') ?: 'DEB',
            ]),
            'paired' => __('The populated side gives the direction. For example, credit :credit with debit empty, or debit :debit with credit empty. The pairing rule determines how zeros are treated.', ['credit' => $credit, 'debit' => $debit]),
            default => $get('settings.positive_direction') === 'debit'
                ? __('The sign determines direction. With positive amounts set to debit, :positive is debit and −:negative is credit.', ['positive' => $credit, 'negative' => $debit])
                : __('The sign determines direction. With positive amounts set to credit, :positive is credit and −:negative is debit.', ['positive' => $credit, 'negative' => $debit]),
        };
    }

    private static function dateHelp(Get $get): string
    {
        $suggestion = $get('date_suggestion');
        if (! is_array($suggestion) || ! is_string($suggestion['format'] ?? null)) {
            return filled($get('bindings.transaction_date')) ? __('ingestion.date_sample_inconclusive') : __('ingestion.date_select_column');
        }

        $format = $suggestion['native'] ? __('Excel date serial (whole days)') : $suggestion['format'];
        $key = $suggestion['native'] && ! $get('date_format_explicit') ? 'date_native_selected' : 'date_sample_suggestion';
        $example = is_string($suggestion['example'] ?? null) ? __('ingestion.date_sample_example', ['date' => $suggestion['example']]) : '';

        return trim(__('ingestion.'.$key, ['format' => $format]).' '.$example);
    }

    /** @return array<string,string> */
    private static function dateOptions(ImportBatch $batch): array
    {
        $example = new DateTimeImmutable('2026-12-03T14:30:00+00:00');
        $options = FinancialDates::formatOptions(isset($batch->parser_metadata['date_system']));
        foreach ($options as $format => $label) {
            if ($format !== 'excel_serial') {
                $options[$format] = $label.' — '.$example->format($format);
            }
        }

        return $options;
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
            'date_format_explicit' => $configuration !== null && isset($settings['date_format']),
            'currency_mode' => $currency === 'source' ? 'source' : ($currency === null ? 'mapped' : 'fixed'),
            'verify_direction' => ($settings['amount_mode'] ?? 'signed') === 'signed' && isset($state['bindings']['direction'])];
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
        if (($settings['amount_mode'] ?? null) === 'signed' && ($data['verify_direction'] ?? null) === false) {
            unset($bindings['direction'], $settings['debit_code'], $settings['credit_code']);
        }
        if (! isset($bindings['external_id'])) {
            unset($settings['stable_external_id']);
        }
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
    public static function columns(ImportBatch $batch, bool $showHeaders): array
    {
        $showHeaders = $showHeaders && isset($batch->parser_metadata['header']['cells']) && ImportBatchResource::can('download', $batch);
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
