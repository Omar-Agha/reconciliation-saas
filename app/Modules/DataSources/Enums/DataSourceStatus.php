<?php

declare(strict_types=1);

namespace App\Modules\DataSources\Enums;

enum DataSourceStatus: string
{
    case Active = 'active';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::Archived => __('Archived'),
        };
    }
}
