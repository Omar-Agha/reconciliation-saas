<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

/** @internal Server-captured publication cutoffs. */
final readonly class PublishedInputBoundary
{
    /** @param array<int, int> $sourceSequences */
    public function __construct(public int $organizationId, public array $sourceSequences) {}
}
