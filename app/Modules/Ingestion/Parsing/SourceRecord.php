<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

final readonly class SourceRecord
{
    /** @param list<array{column:int,type:string,value:string|null,style?:int}> $cells */
    public function __construct(
        public int $position,
        public array $cells,
        public ?int $firstLine = null,
        public ?int $lastLine = null,
    ) {}

    public function width(): int
    {
        return $this->cells === [] ? 0 : $this->cells[array_key_last($this->cells)]['column'];
    }
}
