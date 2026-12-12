<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Matching;

enum FindingOutcome: string
{
    case Ineligible = 'ineligible';
    case AlreadyReconciled = 'already_reconciled';
    case Unmatched = 'unmatched';
    case Ambiguous = 'ambiguous';
    case SearchIncomplete = 'search_incomplete';
    case Discrepancy = 'discrepancy';
    case Proposal = 'proposal';
}
