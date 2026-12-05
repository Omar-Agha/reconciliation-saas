<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\OrganizationAccess;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Models\TransactionSourceContract;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Normalization\SourceIdentityBasis;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

final readonly class RegisterTransactionSourceContract
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    public function execute(User $actor, int $sourceId, TransactionIdentityMode $mode, ?SourceIdentityBasis $basis = null): TransactionSourceContract
    {
        try {
            return $this->access->mutate($actor, OrganizationPermission::ManageDataSources,
                function (Organization $organization, OrganizationMembership $membership) use ($actor, $sourceId, $mode, $basis): TransactionSourceContract {
                    if (! $actor->fresh()?->hasVerifiedEmail() || ! in_array($membership->role, [OrganizationRole::Owner, OrganizationRole::Admin], true)) {
                        throw new AuthorizationException;
                    }
                    $source = DataSource::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($sourceId);
                    if (($mode === TransactionIdentityMode::StableExternal) !== ($basis !== null)) {
                        throw new InvalidArgumentException('invalid_identity_basis');
                    }
                    $encoded = $basis?->encode();
                    $existing = TransactionSourceContract::query()->where('organization_id', $organization->id)
                        ->where('data_source_id', $source->id)->first();

                    if ($existing !== null) {
                        if ($existing->identity_mode !== $mode || $existing->identity_basis !== $encoded) {
                            throw new DomainException('source_identity_contract_immutable');
                        }

                        return $existing;
                    }
                    if (! $source->isActive()) {
                        throw new DomainException('source_archived');
                    }

                    $contract = new TransactionSourceContract;
                    $contract->forceFill([
                        'organization_id' => $organization->id,
                        'data_source_id' => $source->id,
                        'contract_version' => 1,
                        'identity_mode' => $mode,
                        'identity_basis' => $encoded,
                        'approved_by_user_id' => $actor->id,
                        'approved_at' => now(),
                    ])->save();

                    $this->audit->execute(AuditAction::TransactionSourceContractApproved, $contract, $actor, $organization, [
                        'data_source_id' => $source->id,
                        'identity_mode' => $mode->value,
                        'contract_version' => 1,
                    ]);

                    return $contract;
                });
        } catch (QueryException $failure) {
            throw NormalizationStorageException::fromDatabase($failure);
        }
    }
}
