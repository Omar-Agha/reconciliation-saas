<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

enum RunSide: string
{
    case Left = 'left';
    case Right = 'right';
}
