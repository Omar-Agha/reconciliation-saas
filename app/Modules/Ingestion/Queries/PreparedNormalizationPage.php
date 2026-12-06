<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Modules\Transactions\Normalization\PreparedRow;

/** @internal Interpreted evidence for the current fenced checkpoint. */
final readonly class PreparedNormalizationPage
{
    public const ROW_LIMIT = 32;

    /** @param list<PreparedRow> $rows */
    public function __construct(
        public array $rows,
        public bool $exhausted,
        public int $expectedRowCount,
        public int $parserVersion,
        public int $evaluatorVersion,
    ) {}
}
