<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Modules\Reconciliation\Models\ConfigurationVersion;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use Carbon\CarbonImmutable;

final readonly class PolicyVersion
{
    public function __construct(
        public int $id,
        public int $number,
        public MatchingPolicy $policy,
        public int $publishedBy,
        public CarbonImmutable $publishedAt,
    ) {}

    /** @internal Pass only an already scoped version. */
    public static function fromVersion(ConfigurationVersion $version): self
    {
        return new self($version->id, $version->version_number, $version->policy(), $version->published_by_user_id, $version->published_at);
    }
}
