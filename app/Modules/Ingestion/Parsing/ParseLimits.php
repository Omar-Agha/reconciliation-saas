<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ParsingFailure;

final readonly class ParseLimits
{
    public const JOB_TIMEOUT_SECONDS = 60;

    public const LEASE_SECONDS = 120;

    private int $deadline;

    public function __construct(
        public int $fileBytes = 26214400,
        public int $records = 100000,
        public int $columns = 128,
        public int $cellBytes = 8192,
        public int $recordBytes = 262144,
        public int $zipEntries = 512,
        public int $zipBytes = 134217728,
        public int $partBytes = 67108864,
        public int $zipRatio = 500,
        public int $sharedStrings = 100000,
        public int $sharedBytes = 16777216,
        public int $xmlDepth = 32,
        public int $xmlTokenBytes = 65536,
        public int $batchRows = 300,
        public int $batchBytes = 2097152,
        int $seconds = 45,
    ) {
        $this->deadline = hrtime(true) + max(1, min($seconds, self::JOB_TIMEOUT_SECONDS - 5)) * 1_000_000_000;
    }

    public static function configured(): self
    {
        return new self(...(['fileBytes' => max(1, (int) config('ingestion.max_upload_bytes'))] + config('ingestion.parsing')));
    }

    public function check(bool $withinLimit = true): void
    {
        if (! $withinLimit || hrtime(true) >= $this->deadline) {
            throw new ParseException(ParsingFailure::Limit);
        }
    }
}
