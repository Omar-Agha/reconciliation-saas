<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation;

enum ConfigurationStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Archived = 'archived';
}
