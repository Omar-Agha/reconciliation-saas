<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Validation;

final readonly class ExactDecimal
{
    private string $pattern;

    public function __construct(string $separator, private ?string $grouping)
    {
        $decimal = preg_quote($separator, '~');
        $group = preg_quote($grouping ?? '', '~');
        $integer = $grouping === null ? '[0-9]+' : '(?:[0-9]+|[0-9]{1,3}(?:'.$group.'[0-9]{3})+)';
        $this->pattern = '~^([+-]?)('.$integer.')(?:'.$decimal.'([0-9]+))?$~D';
    }

    public function text(string $value): ?string
    {
        if (strlen($value) > 512 || ! preg_match($this->pattern, $value, $parts)) {
            return null;
        }
        $whole = $this->grouping === null ? $parts[2] : str_replace($this->grouping, '', $parts[2]);
        $fraction = $parts[3] ?? '';

        return strlen($whole.$fraction) <= 128 ? $parts[1].$whole.($fraction === '' ? '' : '.'.$fraction) : null;
    }

    public static function xlsx(string $value): ?string
    {
        if (strlen($value) > 150 || ! preg_match('/^([+-]?)([0-9]*)(?:\.([0-9]*))?(?:[eE]([+-]?[0-9]{1,3}))?$/D', $value, $parts)) {
            return null;
        }
        $whole = $parts[2];
        $fraction = $parts[3] ?? '';
        $digits = $whole.$fraction;
        $exponent = (int) ($parts[4] ?? 0);
        if ($digits === '' || strlen($digits) > 128 || abs($exponent) > 128) {
            return null;
        }
        $point = strlen($whole) + $exponent;
        if ($point <= 0) {
            return $parts[1].'0.'.str_repeat('0', -$point).$digits;
        }
        if ($point >= strlen($digits)) {
            return $parts[1].$digits.str_repeat('0', $point - strlen($digits));
        }

        return $parts[1].substr($digits, 0, $point).'.'.substr($digits, $point);
    }

    public static function isZero(string $value): bool
    {
        return strspn($value, '+-0.') === strlen($value);
    }
}
