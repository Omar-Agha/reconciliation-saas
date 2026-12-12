<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

enum ExecutionState: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Failed = 'failed';
    case Blocked = 'blocked';
    case Cancelled = 'cancelled';
    case Completed = 'completed';

    public function canRetry(): bool
    {
        return $this === self::Failed || $this === self::Blocked;
    }
}
