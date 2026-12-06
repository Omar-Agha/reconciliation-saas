<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Models;

use App\Modules\Reconciliation\Policy\MatchingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @internal Immutable published policy.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $configuration_id
 * @property int $version_number
 * @property int $direction_mask
 * @property int $max_forward_days
 * @property int $published_by_user_id
 * @property CarbonImmutable $published_at
 */
final class ConfigurationVersion extends Model
{
    public $timestamps = false;

    protected $table = 'reconciliation_configuration_versions';

    protected function casts(): array
    {
        return ['published_at' => 'immutable_datetime'];
    }

    public function policy(): MatchingPolicy
    {
        $policy = new MatchingPolicy($this->direction_mask, $this->max_forward_days);
        foreach ($policy->attributes() as $key => $value) {
            if ($this->getAttribute($key) !== $value) {
                throw new LogicException('Unsupported stored reconciliation policy.');
            }
        }

        return $policy;
    }
}
