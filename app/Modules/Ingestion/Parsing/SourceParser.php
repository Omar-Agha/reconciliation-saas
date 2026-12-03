<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use Closure;

interface SourceParser
{
    /**
     * @param  resource  $snapshot
     * @param  Closure(SourceRecord): void  $accept
     * @return array<string, mixed>
     */
    public function parse($snapshot, ParserProfile $profile, ParseLimits $limits, Closure $accept): array;
}
