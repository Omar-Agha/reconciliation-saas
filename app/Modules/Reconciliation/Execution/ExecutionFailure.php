<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

enum ExecutionFailure: string
{
    case LockContention = 'lock_contention';
    case Infrastructure = 'infrastructure';
    case WorkerInterrupted = 'worker_interrupted';
    case AuthorityLost = 'authority_lost';
    case UnsupportedVersion = 'unsupported_version';
    case InvalidContract = 'invalid_contract';
    case FinancialInvariant = 'financial_invariant';
    case RetryExhausted = 'retry_exhausted';
    case InputContract = 'input_contract';

    public function automaticRetry(): bool
    {
        return match ($this) {
            self::LockContention, self::Infrastructure, self::WorkerInterrupted => true,
            default => false,
        };
    }
}
