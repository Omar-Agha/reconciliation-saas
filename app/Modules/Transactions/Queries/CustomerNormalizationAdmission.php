<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Models\NormalizationExecution;
use App\Modules\Transactions\Normalization\ConfirmedNormalizationInput;
use App\Modules\Transactions\Normalization\NormalizationException;

final readonly class CustomerNormalizationAdmission
{
    public function __construct(
        private CustomerTransactionAccess $access,
        private CustomerSourceIdentity $sources,
        private ConfirmedNormalizationInput $input,
    ) {}

    public function find(User $actor, int $batchId): ?NormalizationAdmission
    {
        $member = $this->access->member($actor);
        $batch = ImportBatch::query()->where('organization_id', $member->organization_id)->findOrFail($batchId);
        if ($batch->status !== ImportBatchStatus::Prepared) {
            return null;
        }
        $existing = NormalizationExecution::query()->where('organization_id', $member->organization_id)
            ->where('data_source_id', $batch->data_source_id)->where('import_batch_id', $batch->id)->value('id');
        if ($existing !== null) {
            return new NormalizationAdmission(null, $batch->original_filename, null, null, null, $existing, false);
        }

        $source = $this->sources->find($actor, $batch->data_source_id);
        if ($batch->current_validation_id === null) {
            return new NormalizationAdmission($source, $batch->original_filename, null, null, null, null, false);
        }

        try {
            [$pin, $rowCount, $stablePosition] = $this->input->forBatch($batch, $batch->current_validation_id);
        } catch (NormalizationException) {
            return new NormalizationAdmission($source, $batch->original_filename, null, null, null, null, false);
        }

        $admin = CustomerTransactionAccess::administersIdentity($member->role);
        $canStart = $source->mode !== null && ! $source->archived
            && $member->role->allows(OrganizationPermission::ImportFinancialRecords)
            && ($source->mode === TransactionIdentityMode::RowOnly || ($admin && $stablePosition !== null));

        return new NormalizationAdmission($source, $batch->original_filename, $pin, $rowCount, $admin ? $stablePosition : null, null, $canStart);
    }
}
