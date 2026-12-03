<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ScopeTemporaryUploads
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = 'livewire.temporary_file_upload.directory';
        $original = config($key);
        $actorId = $request->user()?->getAuthIdentifier();
        config([$key => $original.'/'.($actorId === null ? 'guest' : (string) $actorId)]);

        try {
            // Uploaded originals use the ingestion download policy and endpoint.
            abort_if($request->routeIs('livewire.preview-file'), 404);

            return $next($request);
        } finally {
            config([$key => $original]);
        }
    }
}
