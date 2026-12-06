<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Models;

use App\Modules\DataSources\Models\DataSource;
use App\Modules\Reconciliation\ConfigurationStatus;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Policy\SourceRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @internal Use the scoped Reconciliation actions and queries.
 *
 * @property int $id
 * @property int $organization_id
 * @property ReconciliationPurpose $purpose_code
 * @property int $left_source_id
 * @property int $right_source_id
 * @property SourceRole $left_role
 * @property SourceRole $right_role
 * @property string $name
 * @property ConfigurationStatus $status
 * @property int|null $active_version_id
 * @property int $created_by_user_id
 * @property CarbonImmutable $created_at
 */
final class Configuration extends Model
{
    public $timestamps = false;

    protected $table = 'reconciliation_configurations';

    protected function casts(): array
    {
        return [
            'purpose_code' => ReconciliationPurpose::class,
            'left_role' => SourceRole::class,
            'right_role' => SourceRole::class,
            'status' => ConfigurationStatus::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<DataSource, $this> */
    public function leftSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    /** @return BelongsTo<DataSource, $this> */
    public function rightSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    /** @return BelongsTo<ConfigurationVersion, $this> */
    public function activeVersion(): BelongsTo
    {
        return $this->belongsTo(ConfigurationVersion::class);
    }
}
