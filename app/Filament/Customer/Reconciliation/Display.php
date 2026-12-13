<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation;

use App\Filament\Customer\Transactions\TransactionDisplay;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Policy\DirectionPair;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Queries\ConfigurationDetails;
use App\Modules\Reconciliation\Queries\ExecutionStatus;
use BackedEnum;

final class Display
{
    /** @param list<BackedEnum> $cases
     * @return array<string,string>
     */
    public static function options(string $prefix, array $cases): array
    {
        $options = [];
        foreach ($cases as $case) {
            $options[(string) $case->value] = __('reconciliation.'.$prefix.'.'.$case->value);
        }

        return $options;
    }

    public static function amount(string $minor, int $scale, string $code): string
    {
        return TransactionDisplay::exact($minor, $scale).' '.$code;
    }

    public static function available(ConfigurationDetails $configuration): bool
    {
        return ! $configuration->left['archived'] && ! $configuration->right['archived']
            && $configuration->left['roleCompatible'] && $configuration->right['roleCompatible'];
    }

    public static function state(ExecutionStatus $status): string
    {
        return $status->state === ExecutionState::Pending && $status->retryAt !== null ? 'waiting_retry' : $status->state->value;
    }

    /** @return list<string> */
    public static function directions(MatchingPolicy $policy): array
    {
        return array_values(array_map(fn (DirectionPair $pair): string => $pair->value,
            array_filter(DirectionPair::cases(), fn (DirectionPair $pair): bool => ($policy->directionMask & $pair->bit()) !== 0)));
    }
}
