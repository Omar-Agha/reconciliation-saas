<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\DataSources\Enums\DataSourceClassification;
use App\Modules\DataSources\Models\DataSource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/** @internal Same-connection coordination with NormalizationAuthority's source row locks. */
final readonly class SourcePublicationGuard
{
    public function __construct(private CustomerTransactionAccess $access) {}

    /** @return array<int, array{active:bool,classification:DataSourceClassification}> keyed by source ID */
    public function lockPair(User $actor, int $firstSource, int $secondSource): array
    {
        $database = DB::connection();
        if ($database->getDriverName() !== 'pgsql' || $database->transactionLevel() < 1
            || ! $database->getPdo()->inTransaction() || $database->scalar('SHOW transaction_isolation') !== 'read committed') {
            throw new LogicException('Source publication coordination requires a PostgreSQL READ COMMITTED transaction.');
        }
        if ($firstSource === $secondSource) {
            throw new InvalidArgumentException('Choose two distinct financial sources.');
        }

        $organizationId = $this->access->member($actor)->organization_id;
        $sources = DataSource::on($database->getName())->where('organization_id', $organizationId)
            ->whereIn('id', [$firstSource, $secondSource])->orderBy('id')->sharedLock()
            ->get(['id', 'archived_at', 'classification']);

        if ($sources->count() !== 2) {
            throw new AuthorizationException;
        }

        return $sources->mapWithKeys(static fn (DataSource $source): array => [
            $source->id => ['active' => $source->isActive(), 'classification' => $source->classification],
        ])->all();
    }
}
