<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\TransactionIdentityMode;
use Carbon\CarbonImmutable;

final readonly class SourceIdentityDetails
{
    /** @param array{namespace:string,identifier_meaning:string,lifetime:string}|null $basis */
    public function __construct(
        public int $sourceId,
        public string $sourceName,
        public bool $archived,
        public ?TransactionIdentityMode $mode,
        public ?int $version,
        public ?int $approvedBy,
        public ?CarbonImmutable $approvedAt,
        public ?array $basis,
        public bool $canRegister,
        public ?string $issuerSuggestion,
        public ?string $mappingIdentifierMeaning,
    ) {}
}
