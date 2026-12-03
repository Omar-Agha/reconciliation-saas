<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Validation;

use App\Modules\Ingestion\Enums\ValidationDiagnostic as Issue;

/**
 * @phpstan-type SourceCell array{column:int,type:string,value:?string,style?:int}
 * @phpstan-type Diagnostic array{code:string,severity:string,field:?string,column:?int}
 */
final readonly class FinancialRowValidator
{
    public const VERSION = 1;

    private const TEXT_TYPES = ['text', 'shared_string', 'inline_string'];

    private const IDENTIFIERS = ['external_id', 'reference', 'settlement_reference'];

    private ExactDecimal $decimal;

    private FinancialDates $dates;

    /** @param array<string,int> $bindings @param array<string,mixed> $settings */
    public function __construct(private array $bindings, private array $settings)
    {
        $this->decimal = new ExactDecimal($settings['decimal_separator'], $settings['grouping_separator']);
        $this->dates = new FinancialDates($settings['date_format'], $settings['date_system'], $settings['timezone_transitions'] ?? []);
    }

    /**
     * @param  list<SourceCell>  $cells
     * @return array{values:array<string,mixed>,issues:list<Diagnostic>,errors:int,warnings:int}
     */
    public function interpret(array $cells, bool $isRepeatedId = false): array
    {
        $positions = array_column($cells, null, 'column');
        $issues = [];
        $values = [];
        $rejected = [];

        foreach ($this->bindings as $field => $column) {
            $cell = $positions[$column] ?? null;
            $required = in_array($field, ['transaction_date', 'amount', 'currency'], true)
                || ($field === 'direction' && $this->settings['amount_mode'] === 'unsigned');
            $issue = match ($cell['type'] ?? null) {
                'formula' => Issue::Formula,
                'error' => Issue::SpreadsheetError,
                default => null,
            };

            if ($issue === null && ($cell === null || $cell['value'] === null || $cell['value'] === '')) {
                if (! $required) {
                    continue;
                }
                $issue = $cell === null ? Issue::MissingPosition : Issue::RequiredValue;
            }
            if ($issue === null) {
                [$value, $issue] = $this->value($field, $cell['value'], $cell['type']);
                if ($issue === null) {
                    $values[$field] = $value;
                }
            }
            if ($issue !== null) {
                $rejected[$field] = true;
                $issues[] = $this->issue($issue, $field);
            }
        }

        if (! isset($this->bindings['currency'])) {
            $values['currency'] = $this->settings['currency'];
        }
        $this->resolveDirection($values, $issues, $rejected);
        if ($isRepeatedId && isset($values['external_id'])) {
            $issues[] = $this->issue(Issue::DuplicateIdentifier, 'external_id');
        }
        $width = $cells === [] ? 0 : $cells[array_key_last($cells)]['column'];
        $warnings = (int) ($width !== $this->settings['header_width']);
        if ($warnings !== 0) {
            $issues[] = $this->issue(Issue::WidthMismatch);
        }

        return ['values' => $values, 'issues' => $issues, 'errors' => count($issues) - $warnings, 'warnings' => $warnings];
    }

    /** @return array{mixed,?Issue} */
    private function value(string $field, string $value, string $type): array
    {
        $isText = in_array($type, self::TEXT_TYPES, true);

        if ($field === 'transaction_date') {
            $date = $this->dates->interpret($value, $type);

            return [$date, $date === null ? Issue::InvalidDate : null];
        }
        if (in_array($field, ['amount', 'debit', 'credit', 'gross', 'fee', 'net'], true)) {
            if (! $isText && $type !== 'number') {
                return [null, Issue::UnsupportedType];
            }
            $amount = $isText ? $this->decimal->text($value) : ExactDecimal::xlsx($value);
            $unsigned = in_array($field, ['debit', 'credit'], true)
                || ($field === 'amount' && $this->settings['amount_mode'] === 'unsigned');

            return [$amount, $amount === null || ($unsigned && str_starts_with($amount, '-')) ? Issue::InvalidAmount : null];
        }
        if ($field === 'direction') {
            $direction = match (true) {
                ! $isText && $type !== 'number' => null,
                $value === $this->settings['debit_code'] => 'debit',
                $value === $this->settings['credit_code'] => 'credit',
                default => null,
            };

            return [$direction, $direction === null ? Issue::InvalidDirection : null];
        }
        if ($field === 'currency') {
            return $isText && preg_match('/^[A-Za-z]{3}$/D', $value)
                ? [strtoupper($value), null] : [null, Issue::InvalidCurrency];
        }
        if (in_array($field, self::IDENTIFIERS, true)) {
            return $isText && strlen($value) <= 255 && trim($value) !== '' && ! preg_match('/[\x00-\x1f\x7f]/', $value)
                ? [$value, null] : [null, Issue::InvalidIdentifier];
        }

        return $isText ? [$value, null] : [null, Issue::UnsupportedType];
    }

    /** @param array<string,mixed> $values @param list<Diagnostic> $issues @param array<string,true> $rejected */
    private function resolveDirection(array &$values, array &$issues, array $rejected): void
    {
        if ($this->settings['amount_mode'] === 'paired') {
            if (isset($rejected['debit']) || isset($rejected['credit'])) {
                return;
            }
            $sides = array_intersect_key($values, ['debit' => true, 'credit' => true]);
            if ($this->settings['pair_policy'] === 'one_nonzero') {
                $sides = array_filter($sides, static fn (string $amount): bool => ! ExactDecimal::isZero($amount));
            }
            if (count($sides) !== 1) {
                $issues[] = $this->issue(Issue::ConflictingSides, 'amount');

                return;
            }
            $direction = array_key_first($sides);
            $values['direction'] = $direction;
            $values['amount'] = $sides[$direction];

            return;
        }

        if ($this->settings['amount_mode'] !== 'signed' || ! isset($values['amount']) || ExactDecimal::isZero($values['amount'])) {
            return;
        }
        $positive = $this->settings['positive_direction'];
        $direction = str_starts_with($values['amount'], '-') ? ($positive === 'credit' ? 'debit' : 'credit') : $positive;
        if (isset($values['direction']) && $values['direction'] !== $direction) {
            $issues[] = $this->issue(Issue::ConflictingDirection, 'direction');
        }
        $values['direction'] = $direction;
    }

    /** @return Diagnostic */
    private function issue(Issue $issue, ?string $field = null): array
    {
        return ['code' => $issue->value, 'severity' => $issue->severity(), 'field' => $field,
            'column' => $field === null ? null : ($this->bindings[$field] ?? null)];
    }
}
