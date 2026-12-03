<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Storage;

use App\Modules\Ingestion\Enums\EvidenceFailure;
use Closure;

final readonly class EvidenceDigest
{
    private function __construct(public int $bytes, public string $sha256) {}

    /**
     * @param  resource  $input
     * @param  resource|null  $copy
     * @param  (Closure(): void)|null  $checkpoint
     */
    public static function read($input, int $maxBytes, $copy = null, ?Closure $checkpoint = null): self
    {
        $hash = hash_init('sha256');
        $bytes = 0;

        while (! feof($input)) {
            $checkpoint?->__invoke();
            $chunk = @fread($input, 65536);

            if ($chunk === false || ($chunk === '' && ! feof($input))) {
                throw new EvidenceException(EvidenceFailure::Unreadable);
            }

            $length = strlen($chunk);

            if ($length > $maxBytes - $bytes) {
                throw new EvidenceException(EvidenceFailure::Mismatch);
            }

            if ($copy !== null && @fwrite($copy, $chunk) !== $length) {
                throw new EvidenceException(EvidenceFailure::Unreadable);
            }

            hash_update($hash, $chunk);
            $bytes += $length;
        }

        return new self($bytes, hash_final($hash));
    }

    public function assertMatches(int $bytes, string $sha256): void
    {
        if ($this->bytes !== $bytes || ! hash_equals($sha256, $this->sha256)) {
            throw new EvidenceException(EvidenceFailure::Mismatch);
        }
    }
}
