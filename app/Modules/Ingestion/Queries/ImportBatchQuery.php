<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

final readonly class ImportBatchQuery
{
    public function __construct(private TenantContext $context) {}

    /** @return Builder<ImportBatch> */
    public function forActor(User $actor): Builder
    {
        Gate::forUser($actor)->authorize('viewAny', ImportBatch::class);

        return ImportBatch::query()->where('organization_id', $this->context->organizationId());
    }
}
