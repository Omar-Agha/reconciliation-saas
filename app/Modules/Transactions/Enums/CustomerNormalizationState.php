<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Enums;

/** Presentation states derived from durable execution conditions. */
enum CustomerNormalizationState: string
{
    case Waiting = 'waiting';
    case Blocked = 'blocked';
    case Processing = 'processing';
    case WaitingRetry = 'waiting_retry';
    case Failed = 'failed';
    case Completed = 'completed';
    case CompletedWithIssues = 'completed_with_issues';

    public function color(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::Failed => 'danger',
            self::Blocked, self::WaitingRetry, self::CompletedWithIssues => 'warning',
            self::Processing => 'info',
            self::Waiting => 'gray',
        };
    }
}
