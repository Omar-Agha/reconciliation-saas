<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final readonly class CustomerTransactionDetail
{
    public function __construct(
        private CustomerTransactionAccess $access,
        private PublishedTransactions $published,
        private PublishedTransactionEvidence $evidence,
    ) {}

    /** @return array{id:int, source:string, amount:string, currency:string, scale:int, date:string, direction:?TransactionDirection, mode:TransactionIdentityMode, externalId:?string, evidence:PublishedFinancialEvidence} */
    public function find(User $actor, int $transactionId): array
    {
        $member = $this->access->member($actor);
        $admin = CustomerTransactionAccess::administersIdentity($member->role);
        $facts = $this->published->transactionQuery($member->organization_id)->whereKey($transactionId)
            ->select('financial_transactions.id', 'financial_transactions.data_source_id', 'financial_transactions.amount_minor',
                'financial_transactions.currency_code', 'financial_transactions.currency_scale', 'financial_transactions.transaction_date',
                'financial_transactions.direction', ...($admin ? ['financial_transactions.stable_external_id'] : []))
            ->selectRaw('financial_transactions.stable_external_id IS NOT NULL AS uses_stable_identity')->firstOrFail();
        $evidence = $this->evidence->find($member->organization_id, $transactionId, $admin) ?? throw new ModelNotFoundException;
        $source = DataSource::query()->where('organization_id', $member->organization_id)->findOrFail($facts->data_source_id, ['name']);

        return [
            'id' => $facts->id,
            'source' => $source->name,
            'amount' => $facts->amount_minor,
            'currency' => $facts->currency_code,
            'scale' => $facts->currency_scale,
            'date' => $facts->transaction_date,
            'direction' => $facts->direction,
            'mode' => $facts->getAttribute('uses_stable_identity') ? TransactionIdentityMode::StableExternal : TransactionIdentityMode::RowOnly,
            'externalId' => $admin ? $facts->stable_external_id : null,
            'evidence' => $evidence,
        ];
    }
}
