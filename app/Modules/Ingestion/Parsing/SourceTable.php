<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ParsingFailure;
use Closure;

final class SourceTable
{
    private ?SourceRecord $header = null;

    private int $width = 0;

    private int $rows = 0;

    private int $blank = 0;

    private int $preamble = 0;

    private int $ragged = 0;

    /** @param Closure(SourceRecord): void $accept */
    public function __construct(private readonly int $headerPosition, private readonly Closure $accept) {}

    public function add(SourceRecord $record): void
    {
        if ($record->position < $this->headerPosition) {
            $this->preamble++;

            return;
        }

        if ($record->position === $this->headerPosition && $record->cells !== []) {
            if (in_array('formula', array_column($record->cells, 'type'), true)) {
                throw new ParseException(ParsingFailure::FormulaHeader);
            }

            $this->header = $record;
            $this->width = $record->width();

            return;
        }

        if ($this->header === null) {
            throw new ParseException(ParsingFailure::Malformed);
        }

        if ($record->cells === []) {
            $this->blank++;

            return;
        }

        $this->rows++;
        $this->width = max($this->width, $record->width());
        $this->ragged += (int) ($this->header->width() !== $record->width());
        ($this->accept)($record);
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        if ($this->header === null) {
            throw new ParseException(ParsingFailure::Malformed);
        }

        return [
            'header' => ['position' => $this->header->position, 'cells' => $this->header->cells,
                'first_line' => $this->header->firstLine, 'last_line' => $this->header->lastLine],
            'column_count' => $this->width,
            'record_count' => $this->rows,
            'blank_records' => $this->blank,
            'preamble_records' => $this->preamble,
            'warnings' => array_filter(['width_mismatch' => $this->ragged, 'empty_data' => (int) ($this->rows === 0)]),
        ];
    }
}
