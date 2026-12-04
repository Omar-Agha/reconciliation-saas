<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use SensitiveParameter;

/** @internal Credential issued by the execution lifecycle. The writer verifies every field against PostgreSQL. */
final readonly class NormalizationClaim
{
    public function __construct(
        public PreparedPin $pin,
        public int $executionId,
        public int $workRevision,
        #[SensitiveParameter] public string $token,
        public int $cursor = 0,
    ) {}

    public function at(int $cursor): self
    {
        return new self($this->pin, $this->executionId, $this->workRevision, $this->token, $cursor);
    }
}
