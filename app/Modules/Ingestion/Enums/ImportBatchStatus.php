<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Enums;

enum ImportBatchStatus: string
{
    case Uploaded = 'uploaded';
    case Parsing = 'parsing';
    case AwaitingMapping = 'awaiting_mapping';
    case Validating = 'validating';
    case Ready = 'ready';
    case Prepared = 'prepared';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function canCancel(): bool
    {
        return in_array($this, [self::Uploaded, self::Parsing, self::Failed], true);
    }

    public function canRetry(): bool
    {
        return $this === self::Failed || $this === self::Cancelled;
    }
}
