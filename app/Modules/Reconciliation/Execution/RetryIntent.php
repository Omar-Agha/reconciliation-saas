<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

enum RetryIntent: string
{
    case Retry = 'retry';
    case Adopt = 'adopt';
}
