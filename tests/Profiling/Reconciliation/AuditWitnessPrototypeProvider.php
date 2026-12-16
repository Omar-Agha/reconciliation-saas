<?php

declare(strict_types=1);

use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

require_once __DIR__.'/audit-witness-prototype.php';

/** Load the proposed function after migrations in an isolated Pest runtime. */
final class AuditWitnessPrototypeProvider extends ServiceProvider
{
    public function boot(): void
    {
        $target = config('database.connections.pgsql');
        $variant = getenv('AUDIT472B2_WITNESS');
        if (! $this->app->environment('testing') || config('database.default') !== 'pgsql'
            || $target['host'] !== '127.0.0.1' || (int) $target['port'] !== 54711
            || $target['database'] !== 'reconciliation_test' || $target['username'] !== 'audit471' || $target['url']
            || ! str_starts_with((string) realpath(base_path()), '/private/tmp/reconciliation-audit471.')
            || ! str_starts_with((string) realpath(storage_path()), '/private/tmp/reconciliation-audit471.')
            || ! in_array($variant, ['replanned', 'replanned-exact'], true)) {
            throw new RuntimeException('Unexpected audit witness Pest target.');
        }

        Event::listen(MigrationsEnded::class, static function (MigrationsEnded $event) use ($variant): void {
            if ($event->method === 'up') {
                DB::unprepared(auditWitnessDefinition($variant));
                if (! DB::scalar("SELECT strpos(pg_get_functiondef('require_reconciliation_financial_commit()'::regprocedure), '/* deferred audit witness */') > 0")) {
                    throw new RuntimeException('The audit witness prototype was not installed.');
                }
            }
        });
    }
}
