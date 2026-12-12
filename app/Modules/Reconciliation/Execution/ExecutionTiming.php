<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

final class ExecutionTiming
{
    public const int SLICE_SECONDS = 30;

    public const int PAGE_MARGIN_SECONDS = 10;

    public const int JOB_TIMEOUT_SECONDS = 60;

    public const int LEASE_SECONDS = 90;

    public const int RESERVATION_SECONDS = 60;

    public const int DISPATCH_PAGE = 100;

    public const int MAX_NO_PROGRESS_FAILURES = 3;

    public const array BACKOFF_SECONDS = [1 => 15, 2 => 30];
}
