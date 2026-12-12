<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ScopeTemporaryUploads;
use App\Modules\IdentityAccess\Console\ProvisionPlatformAdministrator;
use App\Modules\Ingestion\Console\DispatchPendingEvidenceChecks;
use App\Modules\Ingestion\Console\DispatchPendingImportParses;
use App\Modules\Ingestion\Console\DispatchPendingImportValidations;
use App\Modules\Ingestion\Console\PruneUnreferencedImportObjects;
use App\Modules\Ingestion\Console\ReportParserCapabilities;
use App\Modules\Reconciliation\Console\DispatchPendingReconciliations;
use App\Modules\Reconciliation\Console\ReportReconciliationCapabilities;
use App\Modules\Transactions\Console\DispatchPendingNormalizations;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [AuthenticateSession::class, ScopeTemporaryUploads::class, HandleInertiaRequests::class]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->trustHosts(at: fn () => [
            '^'.preg_quote((string) parse_url((string) config('app.url'), PHP_URL_HOST), '/').'$',
        ], subdomains: false);
    })
    ->withCommands([ProvisionPlatformAdministrator::class, DispatchPendingEvidenceChecks::class, DispatchPendingImportParses::class, DispatchPendingImportValidations::class, PruneUnreferencedImportObjects::class, ReportParserCapabilities::class, DispatchPendingNormalizations::class, DispatchPendingReconciliations::class, ReportReconciliationCapabilities::class])
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['token']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );
    })->create();
