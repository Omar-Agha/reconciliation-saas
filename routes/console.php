<?php

use App\Modules\Ingestion\Parsing\ParserSpool;
use App\Modules\Ingestion\Storage\PruneTemporaryUploads;
use App\Modules\Reconciliation\Console\DispatchPendingReconciliations;
use App\Modules\Transactions\Console\DispatchPendingNormalizations;
use Illuminate\Support\Facades\Schedule;

Schedule::command(DispatchPendingNormalizations::class)->everyTenSeconds()->runInBackground();
Schedule::command(DispatchPendingReconciliations::class)->everyTenSeconds()->runInBackground();

Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ingestion:verify-pending')->everyMinute()->withoutOverlapping(3);
Schedule::command('ingestion:prune-orphans')->daily()->withoutOverlapping();
Schedule::command('ingestion:parse-pending')->everyMinute()->withoutOverlapping(3);
Schedule::command('ingestion:validate-pending')->everyMinute()->withoutOverlapping(3);
Schedule::call(ParserSpool::prune(...))->name('ingestion:prune-parser-snapshots')->hourly()->withoutOverlapping();
Schedule::call(PruneTemporaryUploads::class)->name('ingestion:prune-temporary-uploads')->hourly()->withoutOverlapping();
