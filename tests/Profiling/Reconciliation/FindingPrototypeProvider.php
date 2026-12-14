<?php

declare(strict_types=1);

use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Registered exclusively in the disposable test application's provider list. */
final class FindingPrototypeProvider extends ServiceProvider
{
    public function boot(): void
    {
        $storage = realpath(storage_path());
        if (! $this->app->environment('testing')
            || config('database.default') !== 'pgsql'
            || config('database.connections.pgsql.host') !== '127.0.0.1'
            || (int) config('database.connections.pgsql.port') !== 54711
            || config('database.connections.pgsql.database') !== 'reconciliation_test'
            || config('database.connections.pgsql.username') !== 'audit471'
            || config('database.connections.pgsql.url')
            || $storage === false || ! str_starts_with($storage, '/private/tmp/reconciliation-audit471.')
            || ! str_starts_with((string) realpath(base_path()), '/private/tmp/reconciliation-audit471.')
            || config('filesystems.disks.ingestion.root') !== $storage.'/app/private/ingestion'
            || config('filesystems.disks.ingestion-temporary.root') !== $storage.'/app/private/ingestion-temporary') {
            throw new RuntimeException('Unexpected experimental Pest target.');
        }

        Event::listen(MigrationsEnded::class, static function (MigrationsEnded $event): void {
            if ($event->method === 'up') {
                DB::unprepared(file_get_contents(__DIR__.'/finding-prototype.sql'));
                if (! DB::scalar("SELECT strpos(pg_get_functiondef('guard_reconciliation_finding()'::regprocedure), '-- Keep BEFORE ROW enforcement') > 0")) {
                    throw new RuntimeException('Experimental finding guard was not installed.');
                }
            }
        });
    }
}
