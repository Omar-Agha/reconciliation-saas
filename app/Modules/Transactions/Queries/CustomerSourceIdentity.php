<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Transactions\Models\TransactionSourceContract;

final readonly class CustomerSourceIdentity
{
    public function __construct(private CustomerTransactionAccess $access) {}

    public function find(User $actor, int $sourceId): SourceIdentityDetails
    {
        $member = $this->access->member($actor);
        $source = DataSource::query()->where('organization_id', $member->organization_id)
            ->findOrFail($sourceId, ['id', 'archived_at', 'name']);
        $admin = CustomerTransactionAccess::administersIdentity($member->role);
        $contract = TransactionSourceContract::query()
            ->where('organization_id', $member->organization_id)->where('data_source_id', $sourceId)
            ->first(['identity_mode', 'contract_version', 'approved_by_user_id', 'approved_at', ...($admin ? ['identity_basis'] : [])]);
        $statements = $admin && $contract?->identity_basis !== null ? json_decode($contract->identity_basis, true) : null;
        $basis = is_array($statements)
            && is_string($statements['namespace'] ?? null)
            && is_string($statements['identifier_meaning'] ?? null)
            && is_string($statements['lifetime'] ?? null)
            ? ['namespace' => $statements['namespace'], 'identifier_meaning' => $statements['identifier_meaning'], 'lifetime' => $statements['lifetime']]
            : null;

        return new SourceIdentityDetails(
            $sourceId, $source->name, ! $source->isActive(), $contract?->identity_mode, $contract?->contract_version,
            $contract?->approved_by_user_id, $contract?->approved_at, $basis,
            $admin && $source->isActive() && $contract === null,
        );
    }
}
