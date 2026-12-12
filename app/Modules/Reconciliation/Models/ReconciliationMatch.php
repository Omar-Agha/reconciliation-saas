<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Models;

use Illuminate\Database\Eloquent\Model;

/** @internal Used as the audit target for an immutable accepted decision. */
final class ReconciliationMatch extends Model
{
    public $timestamps = false;

    protected $table = 'reconciliation_matches';
}
