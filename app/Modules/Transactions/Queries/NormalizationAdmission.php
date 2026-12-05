<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Normalization\PreparedPin;

final readonly class NormalizationAdmission
{
    public function __construct(
        public ?SourceIdentityDetails $source,
        public string $importName,
        public ?PreparedPin $pin,
        public ?int $rowCount,
        public ?int $stablePosition,
        public ?int $executionId,
        public bool $canStart,
    ) {}
}
