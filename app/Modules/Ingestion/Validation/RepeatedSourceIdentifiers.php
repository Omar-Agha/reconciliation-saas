<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Validation;

use App\Modules\Ingestion\Models\ImportValidation;
use Illuminate\Support\Facades\DB;

final class RepeatedSourceIdentifiers
{
    /** @return array<int,true> */
    public function find(ImportValidation $validation, int $column): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT id FROM (
                SELECT id, count(*) OVER (PARTITION BY (cell->>'value') COLLATE "C") AS occurrences
                FROM import_rows
                CROSS JOIN LATERAL jsonb_path_query_first(cells,
                    '$[*] ? (@.column == $position)', jsonb_build_object('position', CAST(? AS integer))) AS cell
                WHERE organization_id = ? AND import_batch_id = ? AND processing_revision = ?
                  AND cell->>'type' IN ('text', 'shared_string', 'inline_string')
                  AND octet_length(cell->>'value') BETWEEN 1 AND 255
                  AND btrim(cell->>'value') <> '' AND (cell->>'value') COLLATE "C" !~ '[[:cntrl:]]'
            ) AS identifiers
            WHERE occurrences > 1
            SQL, [$column, $validation->organization_id, $validation->import_batch_id, $validation->parsing_revision]);

        return array_fill_keys(array_column($rows, 'id'), true);
    }
}
