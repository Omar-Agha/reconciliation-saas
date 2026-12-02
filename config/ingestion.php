<?php

declare(strict_types=1);

return [
    'disk' => env('INGESTION_DISK', 'ingestion'),
    'max_upload_bytes' => (int) env('INGESTION_MAX_UPLOAD_BYTES', 25 * 1024 * 1024),
    'orphan_grace_seconds' => (int) env('INGESTION_ORPHAN_GRACE_SECONDS', 86400),
];
