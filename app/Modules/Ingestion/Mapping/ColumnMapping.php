<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Mapping;

use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportParsePublication;
use App\Modules\Ingestion\Parsing\ParserProfile;
use App\Modules\Ingestion\Validation\FinancialDates;
use Illuminate\Validation\ValidationException;

final readonly class ColumnMapping
{
    public const VERSION = 1;

    private const FIELDS = [
        'transaction_date', 'amount', 'currency', 'direction', 'debit', 'credit',
        'external_id', 'reference', 'description', 'settlement_reference', 'gross', 'fee', 'net',
    ];

    /** @param array<string,int> $bindings @param array<string,mixed> $settings */
    private function __construct(public array $bindings, public array $settings) {}

    /** @param array<string,mixed> $configuration */
    public static function make(array $configuration, ImportBatch $batch): self
    {
        $bindings = $configuration['bindings'] ?? null;
        $settings = $configuration['settings'] ?? null;
        if (array_diff(array_keys($configuration), ['bindings', 'settings']) !== [] || ! is_array($bindings) || ! is_array($settings)) {
            self::invalid('mapping', 'mapping.invalid_configuration');
        }
        $metadata = $batch->currentPublication()->parser_metadata ?? [];
        $columns = $metadata['column_count'] ?? 0;
        foreach ($bindings as $field => $position) {
            if (! in_array($field, self::FIELDS, true) || ! is_int($position) || $position < 1 || $position > $columns) {
                self::invalid('bindings', 'mapping.invalid_position');
            }
        }
        if (count(array_unique($bindings)) !== count($bindings)) {
            self::invalid('bindings', 'mapping.conflicting_bindings');
        }
        if (! isset($bindings['transaction_date'])) {
            self::invalid('bindings', 'mapping.required_date');
        }

        $settings += ['decimal_separator' => '.', 'grouping_separator' => null, 'stable_external_id' => false];
        $allowed = ['date_format', 'timezone', 'decimal_separator', 'grouping_separator', 'currency',
            'amount_mode', 'positive_direction', 'debit_code', 'credit_code', 'pair_policy', 'stable_external_id'];
        if (array_diff(array_keys($settings), $allowed) !== []) {
            self::invalid('settings', 'mapping.invalid_settings');
        }
        self::validateSettings($bindings, $settings, $metadata);
        ksort($bindings);
        ksort($settings);

        return new self($bindings, $settings);
    }

    /** @return array{bindings:array<string,int>,settings:array<string,mixed>} */
    public function snapshot(): array
    {
        return ['bindings' => $this->bindings, 'settings' => $this->settings];
    }

    public static function structureSignature(ImportBatch $batch, ?ImportParsePublication $publication = null): string
    {
        $publication ??= $batch->currentPublication();
        $metadata = $publication->parser_metadata ?? [];
        $header = $publication->header_evidence ?? [];
        $cells = [];
        foreach ($header['cells'] ?? [] as $cell) {
            $cells[] = [$cell['column'], $cell['type'], $cell['value']];
        }

        return hash('sha256', json_encode([
            $batch->file_format->value, ParserProfile::layoutVersion($publication?->parser_version), $publication?->parser_config['delimiter'] ?? null,
            $metadata['worksheet']['name'] ?? null, $metadata['date_system'] ?? null,
            $header['position'] ?? null, $metadata['column_count'] ?? null, $cells,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    public function effectiveSettings(DataSource $source, ImportBatch $batch, array $overrides): array
    {
        self::checkOverrides($overrides);
        $settings = $overrides + $this->settings;
        $publication = $batch->currentPublication();
        $metadata = $publication->parser_metadata ?? [];
        self::validateSettings($this->bindings, $settings, $metadata);

        if (($settings['currency'] ?? null) === 'source') {
            $settings['currency'] = $source->default_currency;
            if ($settings['currency'] === null) {
                self::invalid('currency', 'mapping.missing_source_currency');
            }
        }
        if (($settings['timezone'] ?? null) === 'source') {
            $settings['timezone'] = $source->timezone;
            if ($settings['timezone'] === null) {
                self::invalid('timezone', 'mapping.missing_source_timezone');
            }
        }
        $settings['diagnostic_limit'] = (int) config('ingestion.validation.detail_rows');
        $settings['date_system'] = $metadata['date_system'] ?? null;
        $settings['header_width'] = max([0, ...array_column($publication?->header_evidence['cells'] ?? [], 'column')]);
        if (isset($settings['timezone'])) {
            $settings['timezone_transitions'] = FinancialDates::captureTimezone($settings['timezone']);
        }

        return $settings;
    }

    /** @param array<string,mixed> $overrides */
    public static function checkOverrides(array $overrides): void
    {
        foreach ($overrides as $key => $value) {
            if (! in_array($key, ['timezone', 'currency'], true) || ! is_string($value) || strlen($value) > 80) {
                self::invalid('settings', 'mapping.invalid_override');
            }
        }
    }

    /** @param array<string,int> $bindings @param array<string,mixed> $settings @param array<string,mixed> $metadata */
    private static function validateSettings(array $bindings, array $settings, array $metadata): void
    {
        $dateFormat = $settings['date_format'] ?? null;
        $timezone = $settings['timezone'] ?? null;
        if (! is_string($dateFormat) || ! FinancialDates::supports($dateFormat)
            || ($dateFormat === 'excel_serial' && ! isset($metadata['date_system']))) {
            self::invalid('date_format', 'mapping.invalid_date_format');
        }
        if (FinancialDates::usesLocalTimezone($dateFormat)) {
            if (! is_string($timezone) || ($timezone !== 'source' && ! in_array($timezone, timezone_identifiers_list(), true))) {
                self::invalid('timezone', 'mapping.required_timezone');
            }
        } elseif ($timezone !== null) {
            self::invalid('timezone', 'mapping.conflicting_timezone');
        }
        if (! in_array($settings['decimal_separator'], ['.', ','], true)
            || ! in_array($settings['grouping_separator'], [null, '.', ',', ' ', "\u{00a0}", "\u{202f}", "'"], true)
            || $settings['grouping_separator'] === $settings['decimal_separator']) {
            self::invalid('decimal_separator', 'mapping.invalid_separators');
        }
        $currency = $settings['currency'] ?? null;
        if (isset($bindings['currency']) ? $currency !== null : (
            ! is_string($currency) || ($currency !== 'source' && ! preg_match('/^[A-Z]{3}$/D', $currency))
        )) {
            self::invalid('currency', 'mapping.currency_resolution_required');
        }
        if (! is_bool($settings['stable_external_id']) || ($settings['stable_external_id'] && ! isset($bindings['external_id']))) {
            self::invalid('external_id', 'mapping.invalid_id_policy');
        }
        self::validateAmountMode($bindings, $settings);
    }

    /** @param array<string,int> $bindings @param array<string,mixed> $settings */
    private static function validateAmountMode(array $bindings, array $settings): void
    {
        $mode = $settings['amount_mode'] ?? null;
        if ($mode === 'paired') {
            if (! isset($bindings['debit'], $bindings['credit']) || isset($bindings['amount']) || isset($bindings['direction'])
                || ! in_array($settings['pair_policy'] ?? null, ['one_populated', 'one_nonzero'], true)) {
                self::invalid('amount', 'mapping.invalid_paired_amount');
            }
        } elseif (! in_array($mode, ['signed', 'unsigned'], true) || ! isset($bindings['amount'])
            || isset($bindings['debit']) || isset($bindings['credit']) || isset($settings['pair_policy'])
            || ($mode === 'unsigned' && ! isset($bindings['direction']))) {
            self::invalid('amount', 'mapping.invalid_amount');
        }

        $positive = $settings['positive_direction'] ?? null;
        if ($mode === 'signed' ? ! in_array($positive, ['debit', 'credit'], true) : $positive !== null) {
            self::invalid('amount', 'mapping.sign_convention_required');
        }

        $debit = $settings['debit_code'] ?? null;
        $credit = $settings['credit_code'] ?? null;
        if (isset($bindings['direction'])) {
            if (! self::directionCode($debit) || ! self::directionCode($credit) || $debit === $credit) {
                self::invalid('direction', 'mapping.invalid_direction_codes');
            }
        } elseif ($debit !== null || $credit !== null) {
            self::invalid('direction', 'mapping.direction_column_required');
        }
    }

    private static function directionCode(mixed $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && strlen($value) <= 32 && trim($value) !== '' && ! preg_match('/[\x00-\x1f\x7f]/', $value);
    }

    private static function invalid(string $field, string $code): never
    {
        throw ValidationException::withMessages([$field => __('ingestion.'.$code)]);
    }
}
