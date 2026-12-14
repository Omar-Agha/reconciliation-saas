<?php

declare(strict_types=1);

$auditStorage = realpath((string) getenv('LARAVEL_STORAGE_PATH'));
if (! app()->environment('testing') || app()->configurationIsCached()
    || config('database.default') !== 'pgsql'
    || ! in_array(config('database.connections.pgsql.database'), ['reconciliation_audit471', 'reconciliation_audit471_small'], true)
    || config('database.connections.pgsql.username') !== 'audit471'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || (int) config('database.connections.pgsql.port') !== 54711
    || config('database.connections.pgsql.url')
    || config('database.redis.default.host') !== '127.0.0.1'
    || (int) config('database.redis.default.port') !== 54712
    || config('database.redis.default.url')
    || ! str_starts_with((string) config('database.redis.options.prefix'), 'audit471_')
    || ! str_starts_with((string) config('horizon.prefix'), 'audit471_')
    || $auditStorage === false || ! str_starts_with($auditStorage, '/private/tmp/reconciliation-audit471.')
    || config('filesystems.disks.local.root') !== $auditStorage.'/app/private'
    || config('filesystems.disks.ingestion.root') !== $auditStorage.'/app/private/ingestion'
    || config('filesystems.disks.ingestion-temporary.root') !== $auditStorage.'/app/private/ingestion-temporary'
    || ! str_starts_with((string) realpath(sys_get_temp_dir()), $auditStorage.'/')) {
    throw new RuntimeException('Unexpected benchmark database, broker, or storage.');
}
