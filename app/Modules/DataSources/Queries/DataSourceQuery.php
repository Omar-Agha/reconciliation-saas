<?php

declare(strict_types=1);

namespace App\Modules\DataSources\Queries;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

final readonly class DataSourceQuery
{
    public function __construct(private TenantContext $context) {}

    /** @return Builder<DataSource> */
    public function forActor(User $actor): Builder
    {
        Gate::forUser($actor)->authorize('viewAny', DataSource::class);

        return DataSource::query()->where('organization_id', $this->context->organizationId());
    }
}
