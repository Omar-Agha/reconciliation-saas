<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ingestion:verify-pending')->everyMinute()->withoutOverlapping();
Schedule::command('ingestion:prune-orphans')->daily()->withoutOverlapping();
