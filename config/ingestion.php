<?php

declare(strict_types=1);

return [
    'disk' => env('INGESTION_DISK', 'ingestion'),
    'max_upload_bytes' => (int) env('INGESTION_MAX_UPLOAD_BYTES', 25 * 1024 * 1024),
    'orphan_grace_seconds' => (int) env('INGESTION_ORPHAN_GRACE_SECONDS', 86400),
    'parser_snapshot_root' => storage_path('app/private/import-parser-snapshots'),
    'parsing' => [
        'records' => max(1, (int) env('INGESTION_MAX_RECORDS', 100000)),
        'columns' => max(1, (int) env('INGESTION_MAX_COLUMNS', 128)),
        'cellBytes' => max(1, (int) env('INGESTION_MAX_CELL_BYTES', 8192)),
        'recordBytes' => max(1, (int) env('INGESTION_MAX_RECORD_BYTES', 262144)),
        'zipEntries' => max(1, (int) env('INGESTION_MAX_ZIP_ENTRIES', 512)),
        'zipBytes' => max(1, (int) env('INGESTION_MAX_ZIP_BYTES', 134217728)),
        'partBytes' => max(1, (int) env('INGESTION_MAX_PART_BYTES', 67108864)),
        'zipRatio' => max(1, (int) env('INGESTION_MAX_ZIP_RATIO', 500)),
        'sharedStrings' => max(1, (int) env('INGESTION_MAX_SHARED_STRINGS', 100000)),
        'sharedBytes' => max(1, (int) env('INGESTION_MAX_SHARED_BYTES', 16777216)),
        'xmlDepth' => max(1, (int) env('INGESTION_MAX_XML_DEPTH', 32)),
        'xmlTokenBytes' => max(1, (int) env('INGESTION_MAX_XML_TOKEN_BYTES', 65536)),
        'batchRows' => max(1, min(500, (int) env('INGESTION_INSERT_BATCH_ROWS', 300))),
        'batchBytes' => max(1, (int) env('INGESTION_INSERT_BATCH_BYTES', 2097152)),
        'seconds' => (int) env('INGESTION_PARSE_SECONDS', 45),
    ],
    'reprocessing' => ['enabled' => (bool) env('INGESTION_REPROCESSING_ENABLED', false)],
    'worker_release' => env('INGESTION_WORKER_RELEASE'),
    'validation' => [
        'max_rows' => max(1, min(100000, (int) env('INGESTION_VALIDATION_MAX_ROWS', 100000))),
        'chunk_rows' => max(1, min(128, (int) env('INGESTION_VALIDATION_CHUNK_ROWS', 64))),
        'detail_rows' => max(0, min(100000, (int) env('INGESTION_VALIDATION_DETAIL_ROWS', 10000))),
        'seconds' => max(1, min(55, (int) env('INGESTION_VALIDATION_SECONDS', 45))),
    ],
];
