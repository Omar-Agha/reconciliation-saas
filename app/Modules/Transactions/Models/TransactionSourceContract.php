<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Models;

use App\Modules\Transactions\Enums\TransactionIdentityMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @internal Access from authorized Transactions actions only.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $data_source_id
 * @property int $contract_version
 * @property TransactionIdentityMode $identity_mode
 * @property string|null $identity_basis
 * @property int $approved_by_user_id
 * @property CarbonImmutable $approved_at
 */
final class TransactionSourceContract extends Model
{
    public $timestamps = false;

    protected $visible = ['id', 'identity_mode', 'contract_version'];

    protected function casts(): array
    {
        return ['identity_mode' => TransactionIdentityMode::class, 'approved_at' => 'immutable_datetime'];
    }
}
