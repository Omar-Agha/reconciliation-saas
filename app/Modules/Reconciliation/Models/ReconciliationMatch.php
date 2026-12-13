<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @internal Use an authorized query to read the immutable decision.
 *
 * @property int $run_id
 * @property int $left_minor
 * @property int $currency_scale
 * @property string $currency_code
 */
final class ReconciliationMatch extends Model
{
    public $timestamps = false;

    protected $table = 'reconciliation_matches';
}
