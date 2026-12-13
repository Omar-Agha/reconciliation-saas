<?php

declare(strict_types=1);

namespace App\Modules\DataSources\Models;

use App\Models\User;
use App\Modules\DataSources\Enums\DataSourceClassification;
use App\Modules\DataSources\Enums\DataSourceStatus;
use App\Modules\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Factories\DataSourceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $organization_id
 * @property string|null $account_label
 * @property string $name
 * @property string|null $default_currency
 * @property string|null $timezone
 * @property DataSourceClassification $classification
 * @property DataSourceStatus $status
 * @property CarbonImmutable|null $archived_at
 * @property int|null $archived_by_user_id
 */
final class DataSource extends Model
{
    /** @use HasFactory<DataSourceFactory> */
    use HasFactory;

    protected $fillable = ['name', 'classification', 'account_label', 'default_currency', 'timezone'];

    protected static function newFactory(): DataSourceFactory
    {
        return DataSourceFactory::new();
    }

    protected function casts(): array
    {
        return [
            'classification' => DataSourceClassification::class,
            'status' => DataSourceStatus::class,
            'archived_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function isActive(): bool
    {
        return $this->archived_at === null;
    }

    public function archive(User $actor): void
    {
        $this->archived_at = now()->toImmutable();
        $this->archived_by_user_id = $actor->id;
    }

    public function restore(): void
    {
        $this->archived_at = null;
        $this->archived_by_user_id = null;
    }

    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        if (($field ?? $this->getRouteKeyName()) === $this->getKeyName() && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return $query->whereRaw('false');
        }

        return parent::resolveRouteBindingQuery($query, $value, $field);
    }
}
