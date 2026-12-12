<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

final class RunSemantics
{
    public const int ENGINE_VERSION = 1;

    public const int LIMIT_VERSION = 1;

    public const int MAX_INPUTS_PER_SIDE = 100_000;

    public const int INPUTS_PER_PAGE = 127;

    public const int MATCHING_PAGE = 64;
}
