<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Enums;

enum EvidenceFailure: string
{
    case Missing = 'evidence_missing';
    case Unreadable = 'evidence_unreadable';
    case Mismatch = 'evidence_mismatch';
}
