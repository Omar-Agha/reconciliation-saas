<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

enum MatchingStage: string
{
    case AwaitingSearch = 'awaiting_search';
    case Searching = 'searching';
    case Evaluating = 'evaluating';
    case Evaluated = 'evaluated';
}
