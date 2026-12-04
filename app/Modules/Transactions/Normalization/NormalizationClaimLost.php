<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use RuntimeException;

/** @internal The delivery no longer owns the checkpoint. */
final class NormalizationClaimLost extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('normalization_claim_lost');
    }
}
