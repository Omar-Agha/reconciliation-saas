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
use Carbon\CarbonImmutable;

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

    public static function outcomeColor(string $outcome): string
    {
        return match ($outcome) {
            'accepted' => 'success',
            'already_reconciled' => 'info',
            'discrepancy' => 'danger',
            'ambiguous', 'search_incomplete', 'eligibility_changed', 'required_reference_changed', 'allocation_unavailable' => 'warning',
            default => 'gray',
        };
    }

    public static function amount(string $minor, int $scale, string $code, bool $groupThousands = false): string
    {
        $decimal = TransactionDisplay::exact($minor, $scale);
        if ($groupThousands) {
            [$integer, $fraction] = array_pad(explode('.', $decimal, 2), 2, null);
            $decimal = preg_replace('/(?<=\d)(?=(?:\d{3})+$)/', ',', $integer).($fraction === null ? '' : '.'.$fraction);
        }

        return $decimal.' '.$code;
    }

    public static function available(ConfigurationDetails $configuration): bool
    {
        return ! $configuration->left['archived'] && ! $configuration->right['archived']
            && $configuration->left['roleCompatible'] && $configuration->right['roleCompatible'];
    }

    public static function decisionTime(CarbonImmutable $time): string
    {
        return $time->setTimezone((string) config('app.timezone'))->translatedFormat('j M Y, H:i T');
    }

    public static function state(ExecutionStatus $status): string
    {
        return match ($status->state) {
            ExecutionState::Pending => $status->retryAt === null ? 'pending' : 'waiting_retry',
            ExecutionState::Processing => $status->workerActive ? 'processing' : 'recovering',
            default => $status->state->value,
        };
    }

    /** @return list<string> */
    public static function directions(MatchingPolicy $policy): array
    {
        return array_values(array_map(fn (DirectionPair $pair): string => $pair->value,
            array_filter(DirectionPair::cases(), fn (DirectionPair $pair): bool => ($policy->directionMask & $pair->bit()) !== 0)));
    }
}
