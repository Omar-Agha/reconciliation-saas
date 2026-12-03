<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Mapping\ColumnMapping;
use App\Modules\Ingestion\Models\MappingTemplate;
use App\Modules\Ingestion\Models\MappingVersion;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

final readonly class MappingTemplateQuery
{
    public function __construct(private TenantContext $context, private ImportBatchQuery $batches) {}

    /** @return Builder<MappingTemplate> */
    public function forActor(User $actor): Builder
    {
        Gate::forUser($actor)->authorize('viewAny', MappingTemplate::class);

        return MappingTemplate::query()->where('organization_id', $this->context->organizationId());
    }

    /** @return Builder<MappingVersion> */
    public function versions(User $actor, int $templateId): Builder
    {
        $template = $this->forActor($actor)->findOrFail($templateId);

        return MappingVersion::query()->where('organization_id', $template->organization_id)
            ->where('data_source_id', $template->data_source_id)->where('mapping_template_id', $template->id);
    }

    /** @return Builder<MappingVersion> */
    public function compatible(User $actor, int $batchId): Builder
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('validateImport', $batch);

        return MappingVersion::query()
            ->where('mapping_versions.organization_id', $batch->organization_id)->where('mapping_versions.data_source_id', $batch->data_source_id)
            ->where('mapping_contract_version', ColumnMapping::VERSION)
            ->where('structure_signature', ColumnMapping::structureSignature($batch))
            ->whereHas('template', fn (Builder $query) => $query->whereNull('archived_at'))
            ->with('template');
    }
}
