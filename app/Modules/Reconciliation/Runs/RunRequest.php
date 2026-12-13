<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

use App\Modules\Transactions\Money\MoneyException;
use App\Modules\Transactions\PreparedCivilDate;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class RunRequest
{
    public string $requestUuid;

    public function __construct(
        public int $configurationId,
        public string $leftFrom,
        public string $leftThrough,
        public string $rightFrom,
        public string $rightThrough,
        public ?string $currencyCode,
        string $requestUuid,
    ) {
        if ($configurationId < 1 || ! Str::isUuid($requestUuid)) {
            throw ValidationException::withMessages(['run' => __('Provide a valid reconciliation configuration and request ID.')]);
        }
        $this->requestUuid = strtolower($requestUuid);
        $this->validateRange('left_dates', $leftFrom, $leftThrough);
        $this->validateRange('right_dates', $rightFrom, $rightThrough);
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        if (array_diff_key($input, array_flip(['configuration_id', 'left_from', 'left_through', 'right_from',
            'right_through', 'currency_code', 'request_uuid'])) !== []) {
            throw ValidationException::withMessages(['run' => __('The reconciliation request includes unsupported fields.')]);
        }

        $configuration = $input['configuration_id'] ?? null;
        $leftFrom = $input['left_from'] ?? null;
        $leftThrough = $input['left_through'] ?? null;
        $rightFrom = $input['right_from'] ?? null;
        $rightThrough = $input['right_through'] ?? null;
        $currency = $input['currency_code'] ?? null;
        $uuid = $input['request_uuid'] ?? null;

        if (! is_int($configuration) || ! is_string($leftFrom) || ! is_string($leftThrough)
            || ! is_string($rightFrom) || ! is_string($rightThrough) || ($currency !== null && ! is_string($currency))
            || ! is_string($uuid)) {
            throw ValidationException::withMessages(['run' => __('Provide the reconciliation configuration, both date ranges and a request ID.')]);
        }

        return new self($configuration, $leftFrom, $leftThrough, $rightFrom, $rightThrough, $currency, $uuid);
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([1, $this->configurationId, $this->leftFrom, $this->leftThrough,
            $this->rightFrom, $this->rightThrough, $this->currencyCode], JSON_THROW_ON_ERROR));
    }

    private function validateRange(string $field, string $from, string $through): void
    {
        if (! self::validRange($from, $through)) {
            throw ValidationException::withMessages([$field => __('Choose a valid inclusive date range of up to 366 calendar days.')]);
        }
    }

    public static function validRange(string $from, string $through): bool
    {
        try {
            PreparedCivilDate::validate($from);
            PreparedCivilDate::validate($through);
            $calendar = new DateTimeZone('UTC');
            $distance = new DateTimeImmutable($from, $calendar)->diff(new DateTimeImmutable($through, $calendar));

            return $distance->invert === 0 && $distance->days <= 365;
        } catch (MoneyException) {
            return false;
        }
    }
}
