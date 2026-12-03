<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Parsing\ParserProfile;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class StartImportParsing
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    /** @param array<string,mixed> $options */
    public function execute(User $actor, int $batchId, array $options): ImportBatch
    {
        return $this->access->mutate($actor, OrganizationPermission::ImportFinancialRecords, function (Organization $organization) use ($actor, $batchId, $options): ImportBatch {
            $scope = ['organization_id' => $organization->id];
            $observed = ImportBatch::query()->where($scope)->findOrFail($batchId);
            Gate::forUser($actor)->authorize('parse', $observed);
            $source = DataSource::query()->where($scope)->lockForUpdate()->findOrFail($observed->data_source_id);
            $batch = ImportBatch::query()->where($scope)->lockForUpdate()->findOrFail($batchId);
            $profile = ParserProfile::make($batch->file_format, $options)->toArray();

            if ($batch->status === ImportBatchStatus::Parsing && $batch->parser_config == $profile) {
                return $batch;
            }
            if ($batch->status !== ImportBatchStatus::Uploaded || ! $source->isActive()) {
                throw ValidationException::withMessages(['batch' => __('Only uploads belonging to an active source may start parsing.')]);
            }

            $batch->parser_version = ParserProfile::VERSION;
            $batch->parser_config = $profile;
            $batch->processing_revision++;
            $batch->scheduleParsing();
            $batch->save();
            $this->audit->execute(AuditAction::ImportBatchParsingStarted, $batch, $actor, $organization, [
                'parser_version' => ParserProfile::VERSION,
            ]);

            return $batch;
        });
    }
}
