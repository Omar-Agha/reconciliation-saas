<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Transactions\Enums\NormalizationFailure;

final readonly class NormalizerVersions
{
    /** @var array<int, NormalizationRules> */
    private array $versions;

    /** @param array<int, NormalizationRules> $additionalVersions */
    public function __construct(NormalizerV1 $versionOne, array $additionalVersions = [], public int $currentVersion = 1)
    {
        $this->versions = [1 => $versionOne] + $additionalVersions;
    }

    public function resolve(int $version): NormalizationRules
    {
        return $this->versions[$version] ?? throw new NormalizationException(NormalizationFailure::NormalizerUnavailable);
    }
}
