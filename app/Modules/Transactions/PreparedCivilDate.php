<?php

declare(strict_types=1);

namespace App\Modules\Transactions;

use App\Modules\Transactions\Money\MoneyError;
use App\Modules\Transactions\Money\MoneyException;
use DateTimeImmutable;
use DateTimeZone;

final class PreparedCivilDate
{
    /** @param array<string, mixed> $evaluated Historical evaluator output at the Transactions boundary */
    public static function fromEvaluated(array $evaluated): string
    {
        $value = $evaluated['value'] ?? null;
        if (! is_string($value)) {
            throw new MoneyException(MoneyError::InvalidCivilDate);
        }
        if (($evaluated['kind'] ?? null) === 'date' && ! array_key_exists('offset_seconds', $evaluated)) {
            self::validate($value);

            return $value;
        }

        $offset = $evaluated['offset_seconds'] ?? null;
        if (($evaluated['kind'] ?? null) !== 'timestamp' || ! is_int($offset) || $offset <= -86400 || $offset >= 86400
            || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $value)) {
            throw new MoneyException(MoneyError::InvalidCivilDate);
        }

        $format = 'Y-m-d\TH:i:s\Z';
        $instant = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'));
        if ($instant === false || $instant->format($format) !== $value) {
            throw new MoneyException(MoneyError::InvalidCivilDate);
        }

        self::validate(substr($value, 0, 10));
        $civilDate = $instant->setTimestamp($instant->getTimestamp() + $offset)->format('Y-m-d');
        self::validate($civilDate);

        return $civilDate;
    }

    public static function validate(string $date): void
    {
        if (! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new MoneyException(MoneyError::InvalidCivilDate);
        }
    }
}
