<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Ingestion\Actions\DownloadImportOriginal;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Storage\EvidenceException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DownloadImportOriginalController
{
    public function __invoke(Request $request, string $organization, string $batch, DownloadImportOriginal $download): StreamedResponse
    {
        $organizationId = filter_var($organization, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $batchId = filter_var($batch, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $actor = $request->user();
        abort_unless($organizationId !== false && $batchId !== false && $actor instanceof User, 404);

        try {
            $file = $download->execute($actor, $organizationId, $batchId);
        } catch (EvidenceException $exception) {
            abort($exception->failure === EvidenceFailure::Missing ? 410 : 503, $exception->getMessage(), [
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return response()->streamDownload(static function () use ($file): void {
            try {
                fpassthru($file->stream);
            } finally {
                fclose($file->stream);
            }
        }, $file->filename, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $file->bytes,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
