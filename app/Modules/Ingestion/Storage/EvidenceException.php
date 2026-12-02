<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Storage;

use App\Modules\Ingestion\Enums\EvidenceFailure;
use RuntimeException;

final class EvidenceException extends RuntimeException
{
    public function __construct(public readonly EvidenceFailure $failure)
    {
        parent::__construct(match ($failure) {
            EvidenceFailure::Missing => __('The original file is unavailable.'),
            EvidenceFailure::Unreadable => __('The original file could not be accessed.'),
            EvidenceFailure::Mismatch => __('The original file did not pass its integrity check.'),
        });
    }
}
