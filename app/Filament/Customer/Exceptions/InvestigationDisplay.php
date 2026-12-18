<?php

declare(strict_types=1);

namespace App\Filament\Customer\Exceptions;

use App\Filament\Customer\Reconciliation\Display;
use App\Modules\Exceptions\CaseStatus;
use App\Modules\Exceptions\ExceptionCase;
use Carbon\CarbonImmutable;
use stdClass;

final class InvestigationDisplay
{
    public static function color(CaseStatus $status): string
    {
        return match ($status) {
            CaseStatus::Open => 'warning',
            CaseStatus::Investigating => 'info',
            CaseStatus::Resolved => 'success',
        };
    }

    public static function assignee(ExceptionCase $case): string
    {
        return $case->getAttribute('assignee_name')
            ?? __($case->assignee_membership_id === null ? 'exceptions.unassigned' : 'exceptions.needs_reassignment');
    }

    public static function classification(?string $value): string
    {
        return __($value === null ? 'exceptions.unclassified' : 'exceptions.classifications.'.$value);
    }

    public static function subject(?string $outcome): string
    {
        return __($outcome === null || $outcome === 'accepted' ? 'exceptions.accepted_case' : 'reconciliation.outcomes.'.$outcome);
    }

    public static function amount(ExceptionCase|stdClass $row): string
    {
        $difference = $row->delta_minor !== null;
        $amount = Display::amount((string) ($row->delta_minor ?? $row->amount_minor), $row->currency_scale, $row->currency_code);

        if (app()->getLocale() === 'ar') {
            $amount = "\u{2066}".$amount."\u{2069}";
        }

        return __($difference ? 'reconciliation.difference' : 'reconciliation.amount').' · '.$amount;
    }

    public static function time(string $timestamp): string
    {
        return Display::decisionTime(CarbonImmutable::parse($timestamp));
    }
}
