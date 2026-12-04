<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Models;

use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\Money\ResolvedCurrency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @internal Use PublishedTransactions for published reads.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $data_source_id
 * @property string|null $stable_external_id
 * @property string $currency_code
 * @property int $currency_scale
 * @property string $amount_minor
 * @property TransactionDirection|null $direction
 * @property string $transaction_date
 * @property int $created_in_execution_id
 * @property int $created_from_observation_id
 * @property CarbonImmutable $created_at
 * @property-read int|null $creation_catalog_version
 */
final class FinancialTransaction extends Model
{
    public $timestamps = false;

    protected $visible = ['id', 'data_source_id', 'currency_code', 'currency_scale', 'amount_minor', 'direction', 'transaction_date'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'string',
            'currency_scale' => 'integer',
            'direction' => TransactionDirection::class,
            'created_at' => 'immutable_datetime',
            'creation_catalog_version' => 'integer',
        ];
    }

    public function resolvedCurrency(CurrencyCatalog $catalog): ResolvedCurrency
    {
        $edition = $this->creation_catalog_version ?? throw new LogicException('Creation catalog edition must be loaded.');

        return $catalog->resolve($edition, $this->currency_code, $this->transaction_date);
    }

    public function primaryAmount(CurrencyCatalog $catalog): Money
    {
        return Money::hydrate([
            'minor_units' => $this->amount_minor,
            'currency' => $this->currency_code,
            'scale' => $this->currency_scale,
        ], $this->resolvedCurrency($catalog));
    }
}
