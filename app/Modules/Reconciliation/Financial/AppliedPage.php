<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Financial;

use App\Modules\Reconciliation\Queries\RunDetails;

final readonly class AppliedPage
{
    /**
     * @param  list<array{left:int,right:int,disposition:ApplyDisposition,matchId:?int}>  $decisions
     */
    public function __construct(public RunDetails $run, public array $decisions = []) {}
}
