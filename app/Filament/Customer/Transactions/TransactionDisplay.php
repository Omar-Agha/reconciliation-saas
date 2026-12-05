<?php

declare(strict_types=1);

namespace App\Filament\Customer\Transactions;

use App\Modules\Transactions\Enums\TransactionIdentityMode;

final class TransactionDisplay
{
    public static function identity(TransactionIdentityMode $mode): string
    {
        return __('transactions.identity.'.$mode->value);
    }

    /** @return array<string,string> */
    public static function identities(): array
    {
        return [
            TransactionIdentityMode::RowOnly->value => self::identity(TransactionIdentityMode::RowOnly),
            TransactionIdentityMode::StableExternal->value => self::identity(TransactionIdentityMode::StableExternal),
        ];
    }

    public static function exact(string $minor, int $scale): string
    {
        $negative = str_starts_with($minor, '-');
        $digits = str_pad(ltrim($minor, '-'), $scale + 1, '0', STR_PAD_LEFT);

        return ($negative ? '-' : '').($scale === 0 ? $digits : substr($digits, 0, -$scale).'.'.substr($digits, -$scale));
    }

    public static function filterId(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    public static function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $value;
    }
}
