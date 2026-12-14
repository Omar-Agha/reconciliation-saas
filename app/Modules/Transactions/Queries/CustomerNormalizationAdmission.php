<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Models\NormalizationExecution;
use App\Modules\Transactions\Normalization\ConfirmedNormalizationInput;
use App\Modules\Transactions\Normalization\NormalizationException;
use Illuminate\Support\Facades\Gate;

final readonly class CustomerNormalizationAdmission
{
    public function __construct(
        private CustomerTransactionAccess $access,
        private CustomerSourceIdentity $sources,
        private ConfirmedNormalizationInput $input,
        private FinancialEvaluators $evaluators,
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

    /** @return array{admission:NormalizationAdmission,referenceMapped:bool,identifierColumn:?string,validationRevision:int} */
    public function review(User $actor, int $batchId): array
    {
        $admission = $this->find($actor, $batchId);
        abort_unless($admission?->canStart && $admission->pin !== null, 403);
        $pin = $admission->pin;
        $batch = ImportBatch::query()->where('organization_id', $pin->organizationId)
            ->where('data_source_id', $pin->sourceId)->findOrFail($pin->batchId);
        $validation = $batch->validations()->findOrFail($pin->validationId);
        $mapping = $this->evaluators->pinnedMapping($validation);
        $identifierColumn = null;
        if ($admission->stablePosition !== null && Gate::forUser($actor)->allows('download', $batch)) {
            $headers = array_column($validation->publication()->header_evidence['cells'] ?? [], 'value', 'column');
            $label = $headers[$admission->stablePosition] ?? null;
            $identifierColumn = is_string($label) && filled($label) ? mb_strimwidth($label, 0, 100, '…') : null;
        }

        return ['admission' => $admission, 'referenceMapped' => isset($mapping['bindings']['reference']),
            'identifierColumn' => $identifierColumn, 'validationRevision' => $validation->revision];
    }
}
