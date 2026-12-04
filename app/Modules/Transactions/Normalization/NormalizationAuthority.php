<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Models\NormalizationExecution;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;

/** @internal Shared scope and lock order for execution and Prepared worker authority. */
final readonly class NormalizationAuthority
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function transaction(Closure $operation): mixed
    {
        try {
            return DB::transaction(function () use ($operation): mixed {
                DB::statement("SET LOCAL lock_timeout = '500ms'");
                DB::statement("SET LOCAL statement_timeout = '3s'");

                return $operation();
            });
        } catch (PDOException $failure) {
            throw NormalizationStorageException::fromDatabase($failure);
        }
    }

    /** @return Builder<NormalizationExecution> */
    public function delivery(int $organizationId, int $executionId, int $revision): Builder
    {
        return NormalizationExecution::query()->whereKey($executionId)
            ->where('organization_id', $organizationId)->where('work_revision', $revision);
    }

    /** Acquire only inside a transaction, before touching any financial records. */
    public function lock(int $organizationId, int $executionId, int $revision, bool $skipLocked = false): ?NormalizationExecution
    {
        $delivery = $this->delivery($organizationId, $executionId, $revision);
        $sourceId = (clone $delivery)->value('data_source_id');
        if (! is_int($sourceId)) {
            return null;
        }

        $suffix = $skipLocked ? ' skip locked' : '';
        $organization = DB::table('organizations')->where('id', $organizationId)->lock('for key share'.$suffix)->first(['id']);
        if ($organization === null) {
            return null;
        }

        $source = DB::table('data_sources')->where('organization_id', $organizationId)->where('id', $sourceId)
            ->lock('for update'.$suffix)->first(['id']);
        if ($source === null) {
            return null;
        }

        return $delivery->where('data_source_id', $sourceId)->lock('for update'.$suffix)->first();
    }

    /** @return Builder<NormalizationExecution> */
    public function live(NormalizationClaim $claim): Builder
    {
        $pin = $claim->pin;
        if ($this->tenant->organizationId() !== $pin->organizationId || ! Str::isUuid($claim->token)) {
            throw new NormalizationException;
        }

        return $this->delivery($pin->organizationId, $claim->executionId, $claim->workRevision)
            ->where('data_source_id', $pin->sourceId)->where('import_batch_id', $pin->batchId)
            ->where('import_validation_id', $pin->validationId)->where('parsing_revision', $pin->parsingRevision)
            ->where('last_source_position', $claim->cursor)->where('lease_token', $claim->token)
            ->where('status', NormalizationStatus::Processing->value)->whereRaw('lease_until > clock_timestamp()')
            ->sourceHead();
    }

    /** @return array{Builder<NormalizationExecution>, NormalizationExecution} */
    public function lockLive(NormalizationClaim $claim): array
    {
        $scope = $this->live($claim)->whereNotNull('claim_start_position');
        if ($this->lock($claim->pin->organizationId, $claim->executionId, $claim->workRevision) === null) {
            throw new NormalizationClaimLost;
        }

        $execution = (clone $scope)->first() ?? throw new NormalizationClaimLost;
        if ($this->evaluatorVersion($execution) !== $claim->pin->evaluatorVersion) {
            throw new NormalizationException;
        }

        return [$scope, $execution];
    }

    /** Narrow authority consumed by Ingestion. It exposes only the verified expected cardinality. */
    public function preparedRowCount(NormalizationClaim $claim): int
    {
        try {
            $execution = $this->live($claim)->whereNotNull('claim_start_position')->first();
        } catch (NormalizationException) {
            throw new NormalizationClaimLost;
        }

        if ($execution === null) {
            throw new NormalizationClaimLost;
        }
        if ($this->evaluatorVersion($execution) !== $claim->pin->evaluatorVersion) {
            throw new NormalizationException;
        }

        return $execution->expected_row_count;
    }

    public function evaluatorVersion(NormalizationExecution $execution): int
    {
        $version = ImportValidation::query()->whereKey($execution->import_validation_id)
            ->where('organization_id', $execution->organization_id)->where('data_source_id', $execution->data_source_id)
            ->where('import_batch_id', $execution->import_batch_id)->where('parsing_revision', $execution->parsing_revision)
            ->value('validator_version');

        return is_int($version) ? $version : throw new NormalizationException;
    }
}
