<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Money;

use JsonSerializable;
use LogicException;

final readonly class Money implements JsonSerializable
{
    private const MAX_DIGITS = '9223372036854775807';

    private function __construct(private int $units, private ResolvedCurrency $currency) {}

    public static function fromMinorUnits(int $minorUnits, ResolvedCurrency $currency): self
    {
        self::require64Bit();
        if ($minorUnits === PHP_INT_MIN) {
            throw new MoneyException(MoneyError::AmountOutOfRange);
        }

        return new self($minorUnits, $currency);
    }

    public static function fromDecimal(string $decimal, ResolvedCurrency $currency): self
    {
        if (! preg_match('/\A([+-]?)([0-9]+)(?:\.([0-9]+))?\z/', $decimal, $parts)) {
            throw new MoneyException(MoneyError::InvalidAmount);
        }

        $fraction = $parts[3] ?? '';
        if (rtrim(substr($fraction, $currency->scale), '0') !== '') {
            throw new MoneyException(MoneyError::ExcessPrecision);
        }
        $minorFraction = str_pad(substr($fraction, 0, $currency->scale), $currency->scale, '0');

        return self::fromDigits($parts[2].$minorFraction, $parts[1] === '-', $currency);
    }

    /** @param array<array-key, mixed> $payload */
    public static function hydrate(array $payload, ResolvedCurrency $currency): self
    {
        $storedUnits = $payload['minor_units'] ?? null;
        $code = $payload['currency'] ?? null;
        $scale = $payload['scale'] ?? null;
        if (count($payload) !== 3 || ! is_string($code) || ! is_int($scale) || ! is_string($storedUnits)
            || ! preg_match('/\A(0|-?[1-9][0-9]*)\z/', $storedUnits)) {
            throw new MoneyException(MoneyError::InvalidMoneyPayload);
        }

        self::requireCompatible($currency, $code, $scale);

        return self::fromDigits(ltrim($storedUnits, '-'), $storedUnits[0] === '-', $currency);
    }

    public function currencyCode(): string
    {
        return $this->currency->code;
    }

    public function scale(): int
    {
        return $this->currency->scale;
    }

    public function minorUnits(): int
    {
        return $this->units;
    }

    public function equals(self $other): bool
    {
        return $this->units === $other->units
            && $this->currencyCode() === $other->currencyCode()
            && $this->scale() === $other->scale();
    }

    public function compare(self $other): int
    {
        self::requireCompatible($this->currency, $other->currencyCode(), $other->scale());

        return $this->units <=> $other->units;
    }

    public function add(self $other): self
    {
        self::requireCompatible($this->currency, $other->currencyCode(), $other->scale());

        return $this->shift($other->units);
    }

    public function subtract(self $other): self
    {
        self::requireCompatible($this->currency, $other->currencyCode(), $other->scale());

        return $this->shift(-$other->units);
    }

    public function negate(): self
    {
        return new self(-$this->units, $this->currency);
    }

    public function magnitude(): self
    {
        return $this->units < 0 ? $this->negate() : $this;
    }

    public function isZero(): bool
    {
        return $this->units === 0;
    }

    public function toDecimal(): string
    {
        if ($this->scale() === 0) {
            return (string) $this->units;
        }

        $digits = str_pad((string) $this->magnitude()->units, $this->scale() + 1, '0', STR_PAD_LEFT);

        return ($this->units < 0 ? '-' : '').substr($digits, 0, -$this->scale()).'.'.substr($digits, -$this->scale());
    }

    /** @return array{minor_units: string, currency: string, scale: int} */
    public function jsonSerialize(): array
    {
        return ['minor_units' => (string) $this->units, 'currency' => $this->currencyCode(), 'scale' => $this->scale()];
    }

    private static function fromDigits(string $digits, bool $negative, ResolvedCurrency $currency): self
    {
        self::require64Bit();
        $digits = ltrim($digits, '0');
        $length = strlen($digits);
        $maxLength = strlen(self::MAX_DIGITS);
        if ($length > $maxLength || ($length === $maxLength && strcmp($digits, self::MAX_DIGITS) > 0)) {
            throw new MoneyException(MoneyError::AmountOutOfRange);
        }

        $units = (int) $digits;

        return new self($negative ? -$units : $units, $currency);
    }

    private static function require64Bit(): void
    {
        if (PHP_INT_SIZE !== 8) {
            throw new LogicException('Money requires 64-bit PHP.');
        }
    }

    private static function requireCompatible(ResolvedCurrency $currency, string $code, int $scale): void
    {
        if ($currency->code !== $code) {
            throw new MoneyException(MoneyError::CurrencyMismatch);
        }
        if ($currency->scale !== $scale) {
            throw new MoneyException(MoneyError::ScaleMismatch);
        }
    }

    private function shift(int $delta): self
    {
        if (($delta > 0 && $this->units > PHP_INT_MAX - $delta)
            || ($delta < 0 && $this->units < -PHP_INT_MAX - $delta)) {
            throw new MoneyException(MoneyError::ArithmeticOverflow);
        }

        return new self($this->units + $delta, $this->currency);
    }
}
