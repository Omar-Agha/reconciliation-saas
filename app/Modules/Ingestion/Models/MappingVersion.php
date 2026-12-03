<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $data_source_id
 * @property int $mapping_template_id
 * @property int $version_number
 * @property int $mapping_contract_version
 * @property string $structure_signature
 * @property array<string,mixed> $configuration
 * @property int $created_by_user_id
 * @property CarbonImmutable $created_at
 */
final class MappingVersion extends Model
{
    public $timestamps = false;

    protected $hidden = ['configuration', 'structure_signature'];

    protected function casts(): array
    {
        return ['configuration' => 'array', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<MappingTemplate,$this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(MappingTemplate::class, 'mapping_template_id');
    }

    /** @return BelongsTo<User,$this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
