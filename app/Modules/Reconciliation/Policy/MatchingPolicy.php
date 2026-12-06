<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Policy;

use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\PreparedCivilDate;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class MatchingPolicy
{
    public const int SCHEMA_VERSION = 1;

    public const string STRATEGY = 'exact_shared_reference';

    public const int STRATEGY_VERSION = 1;

    public const string AMOUNT_BASIS = 'exact_primary';

    public const string UNIT_POLICY = 'same_currency_and_scale';

    public const string REFERENCE_POLICY = 'exact_bytes';

    public const string CARDINALITY = 'one_to_one';

    public function __construct(public int $directionMask, public int $maxForwardDays = 0)
    {
        if ($directionMask < 1 || $directionMask > 15 || $maxForwardDays < 0 || $maxForwardDays > 3) {
            throw new InvalidArgumentException('Unsupported reconciliation policy.');
        }
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        if (array_diff_key($input, array_flip(['direction_pairs', 'max_forward_days'])) !== []) {
            throw ValidationException::withMessages(['policy' => __('The matching policy includes unsupported settings.')]);
        }

        $directions = $input['direction_pairs'] ?? null;
        if (! is_array($directions) || ! array_is_list($directions) || $directions === [] || count($directions) > 4) {
            throw ValidationException::withMessages(['direction_pairs' => __('Select the allowed source direction pairings.')]);
        }

        $mask = 0;
        foreach ($directions as $direction) {
            $pair = is_string($direction) ? DirectionPair::tryFrom($direction) : null;
            if ($pair === null || ($mask & $pair->bit()) !== 0) {
                throw ValidationException::withMessages(['direction_pairs' => __('Select distinct supported source direction pairings.')]);
            }
            $mask |= $pair->bit();
        }

        $delay = array_key_exists('max_forward_days', $input) ? $input['max_forward_days'] : 0;
        if (! is_int($delay) || $delay < 0 || $delay > 3) {
            throw ValidationException::withMessages(['max_forward_days' => __('Choose a forward delay between zero and three calendar days.')]);
        }

        return new self($mask, $delay);
    }

    public function allowsDirections(TransactionDirection $left, TransactionDirection $right): bool
    {
        return ($this->directionMask & DirectionPair::ordered($left, $right)->bit()) !== 0;
    }

    public function allowsCivilDates(string $left, string $right): bool
    {
        PreparedCivilDate::validate($left);
        PreparedCivilDate::validate($right);
        $calendar = new DateTimeZone('UTC');
        $days = new DateTimeImmutable($left, $calendar)->diff(new DateTimeImmutable($right, $calendar));
        $difference = (int) $days->format('%r%a');

        return $difference >= 0 && $difference <= $this->maxForwardDays;
    }

    /** @return array<string, int|string> */
    public function attributes(): array
    {
        return [
            'policy_schema_version' => self::SCHEMA_VERSION,
            'strategy_code' => self::STRATEGY,
            'strategy_version' => self::STRATEGY_VERSION,
            'amount_basis' => self::AMOUNT_BASIS,
            'unit_policy' => self::UNIT_POLICY,
            'reference_policy' => self::REFERENCE_POLICY,
            'cardinality' => self::CARDINALITY,
            'direction_mask' => $this->directionMask,
            'max_forward_days' => $this->maxForwardDays,
        ];
    }
}
