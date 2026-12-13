<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Transactions\Models\TransactionSourceContract;
use Illuminate\Database\Eloquent\Builder;

final readonly class CustomerSourceIdentity
{
    public function __construct(private CustomerTransactionAccess $access) {}

    public function find(User $actor, int $sourceId): SourceIdentityDetails
    {
        return $this->details($actor, $sourceId, forMapping: false);
    }

    public function forMapping(User $actor, int $sourceId): SourceIdentityDetails
    {
        return $this->details($actor, $sourceId, forMapping: true);
    }

    /** @return Builder<TransactionSourceContract> */
    public static function forListedSource(): Builder
    {
        return TransactionSourceContract::query()
            ->whereColumn('transaction_source_contracts.organization_id', 'data_sources.organization_id')
            ->whereColumn('transaction_source_contracts.data_source_id', 'data_sources.id');
    }

    private function details(User $actor, int $sourceId, bool $forMapping): SourceIdentityDetails
    {
        $member = $this->access->member($actor, $forMapping
            ? OrganizationPermission::ImportFinancialRecords
            : OrganizationPermission::ViewFinancialRecords);
        $source = DataSource::query()->where('organization_id', $member->organization_id)
            ->findOrFail($sourceId, ['id', 'archived_at', 'name', 'account_label']);
        $admin = CustomerTransactionAccess::administersIdentity($member->role);
        $contract = TransactionSourceContract::query()
            ->where('organization_id', $member->organization_id)->where('data_source_id', $sourceId)
            ->first(['identity_mode', 'contract_version', 'approved_by_user_id', 'approved_at', ...($admin || $forMapping ? ['identity_basis'] : [])]);
        $statements = $contract?->identity_basis !== null ? json_decode($contract->identity_basis, true) : null;
        $basis = $admin && is_array($statements)
            && is_string($statements['namespace'] ?? null)
            && is_string($statements['identifier_meaning'] ?? null)
            && is_string($statements['lifetime'] ?? null)
            ? ['namespace' => $statements['namespace'], 'identifier_meaning' => $statements['identifier_meaning'], 'lifetime' => $statements['lifetime']]
            : null;

        return new SourceIdentityDetails(
            $sourceId, $source->name, ! $source->isActive(), $contract?->identity_mode, $contract?->contract_version,
            $contract?->approved_by_user_id, $contract?->approved_at, $basis,
            $admin && $source->isActive() && $contract === null,
            $admin ? (filled($source->account_label) ? $source->account_label : $source->name) : null,
            $forMapping && is_string($statements['identifier_meaning'] ?? null) ? $statements['identifier_meaning'] : null,
        );
    }
}
