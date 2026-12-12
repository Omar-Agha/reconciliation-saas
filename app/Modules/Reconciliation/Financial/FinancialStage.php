<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Financial;

enum FinancialStage: string
{
    case AwaitingApply = 'awaiting_apply';
    case Applying = 'applying';
    case Applied = 'applied';
    case Reporting = 'reporting';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
