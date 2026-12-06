<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Mapping\ColumnMapping;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\MappingTemplate;
use App\Modules\Ingestion\Models\MappingVersion;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use Illuminate\Validation\ValidationException;

final readonly class ManageMappingTemplates
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    public function create(User $actor, int $sourceId, string $name): MappingTemplate
    {
        return $this->access->mutate($actor, OrganizationPermission::ManageDataSources, function (Organization $organization) use ($actor, $sourceId, $name): MappingTemplate {
            $source = $this->activeSource($organization, $sourceId);
            $name = trim($name);
            if ($name === '' || ! mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 120 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
                throw ValidationException::withMessages(['name' => __('Enter a mapping template name of up to 120 characters.')]);
            }
            if (MappingTemplate::query()->where('organization_id', $organization->id)->where('data_source_id', $source->id)
                ->whereRaw('name_key = lower(?)', [$name])->exists()) {
                throw ValidationException::withMessages(['name' => __('A template already uses this name for the source.')]);
            }

            $template = new MappingTemplate;
            $template->organization_id = $organization->id;
            $template->data_source_id = $source->id;
            $template->name = $name;
            $template->created_by_user_id = $actor->id;
            $template->created_at = now()->toImmutable();
            $template->save();
            $this->audit->execute(AuditAction::MappingTemplateCreated, $template, $actor, $organization);

            return $template;
        });
    }

    /** @param array<string,mixed> $configuration */
    public function publishVersion(User $actor, int $sourceId, int $templateId, int $batchId, array $configuration): MappingVersion
    {
        return $this->access->mutate($actor, OrganizationPermission::ManageDataSources, function (Organization $organization) use ($actor, $sourceId, $templateId, $batchId, $configuration): MappingVersion {
            $source = $this->activeSource($organization, $sourceId);
            $scope = ['organization_id' => $organization->id, 'data_source_id' => $source->id];
            $batch = ImportBatch::query()->where($scope)->whereNotNull('published_revision')->lockForUpdate()->findOrFail($batchId);
            if ($batch->reprocess_request_id !== null) {
                throw ValidationException::withMessages(['batch' => __('Resolve reprocessing before changing this import mapping.')]);
            }
            $template = MappingTemplate::query()->where($scope)->lockForUpdate()->findOrFail($templateId);
            if ($template->archived_at !== null) {
                throw ValidationException::withMessages(['template' => __('An archived template cannot publish versions.')]);
            }
            $mapping = ColumnMapping::make($configuration, $batch);
            $sequence = MappingVersion::query()->where($scope)->where('mapping_template_id', $template->id)->max('version_number');

            $version = new MappingVersion;
            $version->organization_id = $organization->id;
            $version->data_source_id = $source->id;
            $version->mapping_template_id = $template->id;
            $version->version_number = (int) $sequence + 1;
            $version->mapping_contract_version = ColumnMapping::VERSION;
            $version->structure_signature = ColumnMapping::structureSignature($batch);
            $version->configuration = $mapping->snapshot();
            $version->created_by_user_id = $actor->id;
            $version->created_at = now()->toImmutable();
            $version->save();
            $this->audit->execute(AuditAction::MappingVersionCreated, $version, $actor, $organization, ['version_number' => $version->version_number]);

            return $version;
        });
    }

    public function archive(User $actor, int $sourceId, int $templateId): MappingTemplate
    {
        return $this->access->mutate($actor, OrganizationPermission::ManageDataSources, function (Organization $organization) use ($actor, $sourceId, $templateId): MappingTemplate {
            $template = MappingTemplate::query()->where('organization_id', $organization->id)->where('data_source_id', $sourceId)
                ->lockForUpdate()->findOrFail($templateId);
            if ($template->archived_at === null) {
                $template->archived_at = now()->toImmutable();
                $template->archived_by_user_id = $actor->id;
                $template->save();
                $this->audit->execute(AuditAction::MappingTemplateArchived, $template, $actor, $organization);
            }

            return $template;
        });
    }

    private function activeSource(Organization $organization, int $sourceId): DataSource
    {
        $source = DataSource::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($sourceId);
        if (! $source->isActive()) {
            throw ValidationException::withMessages(['source' => __('Restore the data source before managing its mappings.')]);
        }

        return $source;
    }
}
