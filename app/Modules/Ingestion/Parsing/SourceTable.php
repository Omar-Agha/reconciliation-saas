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

    /** @var list<int> */
    private array $blankPositions = [];

    private int $preamble = 0;

    private int $ragged = 0;

    /** @param Closure(SourceRecord): void $accept */
    public function __construct(private readonly ParserProfile $profile, private readonly Closure $accept) {}

    public function add(SourceRecord $record): void
    {
        if ($record->position < $this->profile->header) {
            $this->preamble++;

            return;
        }

        if ($record->position === $this->profile->header && $record->cells !== []) {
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

        if ($record->cells === [] || ($this->profile->skipsFinanciallyEmptyRows() && $record->isFinanciallyEmpty())) {
            $this->blank++;
            if ($this->profile->skipsFinanciallyEmptyRows() && count($this->blankPositions) < 10) {
                $this->blankPositions[] = $record->position;
            }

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

        $scan = $this->profile->skipsFinanciallyEmptyRows()
            ? ['data_records_scanned' => $this->rows + $this->blank, 'blank_position_sample' => $this->blankPositions]
            : [];

        return [
            'header' => ['position' => $this->header->position, 'cells' => $this->header->cells,
                'first_line' => $this->header->firstLine, 'last_line' => $this->header->lastLine],
            'column_count' => $this->width,
            'record_count' => $this->rows,
            'blank_records' => $this->blank,
            'preamble_records' => $this->preamble,
            'warnings' => array_filter(['width_mismatch' => $this->ragged, 'empty_data' => (int) ($this->rows === 0)]),
        ] + $scan;
    }
}
