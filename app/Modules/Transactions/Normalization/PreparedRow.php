<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

/** @internal Input from an authorized historical evaluator replay. */
final readonly class PreparedRow
{
    /**
     * @param  array<string, mixed>  $values
     * @param  list<array{code: string, severity: string, field: ?string, column: ?int}>  $issues
     */
    public function __construct(
        public PreparedPin $pin,
        public int $id,
        public int $position,
        public array $values,
        public array $issues = [],
    ) {}
}
