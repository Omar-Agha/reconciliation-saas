<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

final readonly class RowRejection
{
    public function __construct(public string $code, public ?string $trustedKey) {}
}
