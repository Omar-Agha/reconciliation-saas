<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Enums;

enum NormalizationStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case CompletedWithIssues = 'completed_with_issues';
    case Failed = 'failed';

    public const PUBLISHED = [self::Completed->value, self::CompletedWithIssues->value];
}
