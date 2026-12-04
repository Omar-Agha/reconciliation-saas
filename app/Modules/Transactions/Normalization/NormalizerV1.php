<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\Money\MoneyError;
use App\Modules\Transactions\Money\MoneyException;
use App\Modules\Transactions\PreparedCivilDate;

final readonly class NormalizerV1 implements NormalizationRules
{
    public function __construct(private CurrencyCatalog $catalog, private FinancialComparisonV1 $comparison = new FinancialComparisonV1) {}

    public function normalize(PreparedRow $row, TransactionIdentityMode $identityMode, int $catalogEdition): NormalizedCandidate|RowRejection
    {
        foreach ($row->issues as $issue) {
            if ($issue['severity'] !== 'warning') {
                throw new NormalizationException;
            }
        }

        $values = $row->values;
        $key = $this->text($values, 'external_id', true);
        $trustedKey = $identityMode === TransactionIdentityMode::StableExternal ? $key : null;
        $reference = $this->text($values, 'reference', true);
        $settlementReference = $this->text($values, 'settlement_reference', true);
        $description = $this->text($values, 'description');
        $currency = $this->text($values, 'currency') ?? throw new NormalizationException;
        $date = $values['transaction_date'] ?? null;
        if (! is_array($date)
            || ! is_string($date['value'] ?? null)
            || ! in_array($date['kind'] ?? null, ['date', 'timestamp'], true)) {
            throw new NormalizationException;
        }

        $direction = null;
        if (($code = $this->text($values, 'direction')) !== null) {
            $direction = TransactionDirection::tryFrom($code) ?? throw new NormalizationException;
        }

        $amounts = ['primary' => $this->text($values, 'amount') ?? throw new NormalizationException];
        foreach (['gross', 'fee', 'net'] as $field) {
            if (($lexeme = $this->text($values, $field)) !== null) {
                $amounts[$field] = $lexeme;
            }
        }
        foreach ($amounts as $lexeme) {
            if (! preg_match('/\A[+-]?[0-9]+(?:\.[0-9]+)?\z/', $lexeme)) {
                throw new NormalizationException;
            }
        }
        if ($direction === null && strspn($amounts['primary'], '+-0.') !== strlen($amounts['primary'])) {
            throw new NormalizationException;
        }

        try {
            $civilDate = PreparedCivilDate::fromEvaluated($date);
            $resolved = $this->catalog->resolve($catalogEdition, $currency, $civilDate);
        } catch (MoneyException $failure) {
            return match ($failure->reason) {
                MoneyError::UnsupportedCurrency, MoneyError::UnsupportedCurrencyHistory => new RowRejection($failure->reason->value, $trustedKey),
                MoneyError::CatalogUnavailable => throw new NormalizationException(NormalizationFailure::CatalogUnavailable),
                default => throw new NormalizationException,
            };
        }

        $money = [];
        foreach ($amounts as $field => $lexeme) {
            try {
                $money[$field] = Money::fromDecimal($lexeme, $resolved);
            } catch (MoneyException $failure) {
                if (! in_array($failure->reason, [MoneyError::AmountOutOfRange, MoneyError::ExcessPrecision], true)) {
                    throw new NormalizationException;
                }

                $prefix = $field === 'primary' ? '' : $field.'_';

                return new RowRejection($prefix.$failure->reason->value, $trustedKey);
            }
        }

        $primary = $money['primary']->magnitude();
        unset($money['primary']);
        $instant = $date['kind'] === 'timestamp' ? $date['value'] : null;
        $offset = $date['offset_seconds'] ?? null;

        return new NormalizedCandidate(
            new FinancialFacts($primary, $civilDate, $direction, $instant, $money),
            $trustedKey,
            is_int($offset) ? $offset : null,
            $reference,
            $settlementReference,
            $description !== null && strlen($description) <= 8192 ? $description : null,
        );
    }

    public function differences(FinancialFacts $canonicalWithHistory, FinancialFacts $candidate): array
    {
        return $this->comparison->differences($canonicalWithHistory, $candidate);
    }

    /** @param array<string, mixed> $values */
    private function text(array $values, string $field, bool $identifier = false): ?string
    {
        if (! array_key_exists($field, $values)) {
            return null;
        }

        $value = $values[$field];
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")
            || ($identifier && (strlen($value) > 255 || trim($value, ' ') === '' || preg_match('/[\x00-\x1f\x7f]/', $value)))) {
            throw new NormalizationException;
        }

        return $value;
    }
}
