<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Validation\FinancialDates;
use Illuminate\Support\Facades\Gate;

final readonly class DateColumnSuggestion
{
    private const SAMPLE_SIZE = 12;

    public function __construct(private ImportBatchQuery $batches) {}

    /** @return array{format:string,example:?string,native:bool}|null */
    public function find(User $actor, int $batchId, int $position): ?array
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('validateImport', $batch);
        $publication = $batch->currentPublication();
        if ($publication === null || $position < 1 || $position > ($publication->parser_metadata['column_count'] ?? 0)) {
            return null;
        }

        $cells = $publication->rows()->orderBy('source_position')->limit(self::SAMPLE_SIZE)->get(['cells'])
            ->map(static fn (ImportRow $row) => collect($row->cells)->firstWhere('column', $position))
            ->filter(static fn (?array $cell): bool => $cell !== null && ($cell['value'] ?? '') !== '');

        if ($cells->isEmpty()) {
            return null;
        }

        $dateSystem = $publication->parser_metadata['date_system'] ?? null;
        $styles = $publication->parser_metadata['styles'] ?? [];
        $native = $cells->every(static fn (array $cell): bool => $cell['type'] === 'date_number'
            && self::hasCalendarFormat($styles[$cell['style'] ?? 0] ?? []));
        $formats = $native ? ['excel_serial'] : array_filter(
            array_keys(FinancialDates::formatOptions(false)),
            static fn (string $format): bool => ! FinancialDates::usesLocalTimezone($format),
        );
        $matches = [];
        foreach ($formats as $format) {
            $dates = new FinancialDates($format, $dateSystem);
            $first = null;
            foreach ($cells as $cell) {
                $interpreted = $dates->interpret($cell['value'], $cell['type']);
                if ($interpreted === null) {
                    continue 2;
                }
                $first ??= $interpreted['value'];
            }
            $matches[$format] = $first;
        }

        if (count($matches) !== 1) {
            return null;
        }

        $format = array_key_first($matches);

        return ['format' => $format, 'example' => Gate::forUser($actor)->allows('download', $batch) ? $matches[$format] : null, 'native' => $native];
    }

    /** @param array{number_format_id?:int,format_code?:?string} $style */
    private static function hasCalendarFormat(array $style): bool
    {
        $code = $style['format_code'] ?? null;
        if ($code === null) {
            return in_array($style['number_format_id'] ?? null, [14, 15, 16, 17, 22], true);
        }

        // A time-only format can also be tagged date_number by the parser.
        $tokens = preg_replace('/"[^"]*"|\\\\.|\[[^\]]*\]/', '', $code) ?? '';

        return ! str_contains($tokens, ';') && preg_match('/[yd]/i', $tokens) === 1;
    }
}
