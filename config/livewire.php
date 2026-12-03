<?php

declare(strict_types=1);

return [
    'temporary_file_upload' => [
        'disk' => 'ingestion-temporary',
        'directory' => 'uploads',
        'rules' => ['required', 'file', 'extensions:csv,xlsx', 'max:'.max(1, (int) ceil((int) env('INGESTION_MAX_UPLOAD_BYTES', 26214400) / 1024))],
        'middleware' => ['auth', 'verified', 'throttle:12,1'],
        'preview_mimes' => [],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],
];
