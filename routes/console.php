<?php

use App\Modules\Ingestion\Parsing\ParserSpool;
use Illuminate\Support\Facades\Schedule;

Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ingestion:verify-pending')->everyMinute()->withoutOverlapping();
Schedule::command('ingestion:prune-orphans')->daily()->withoutOverlapping();
Schedule::command('ingestion:parse-pending')->everyMinute()->withoutOverlapping();
Schedule::command('ingestion:validate-pending')->everyMinute()->withoutOverlapping();
Schedule::call(ParserSpool::prune(...))->name('ingestion:prune-parser-snapshots')->hourly()->withoutOverlapping();
