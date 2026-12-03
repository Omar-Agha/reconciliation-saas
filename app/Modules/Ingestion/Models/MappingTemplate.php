<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $data_source_id
 * @property string $name
 * @property int $created_by_user_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $archived_at
 * @property int|null $archived_by_user_id
 */
final class MappingTemplate extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'archived_at' => 'immutable_datetime'];
    }
}
