<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use App\Modules\Transactions\Models\NormalizationExecution;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** @internal Reserve under the source and execution locks, then deliver only after commit. */
final readonly class DispatchNormalization
{
    public function __construct(private NormalizationAuthority $authority) {}

    public function reserve(NormalizationExecution $execution): bool
    {
        $organization = $execution->organization_id;
        $id = $execution->id;
        $revision = $execution->work_revision;
        $reserved = $this->authority->delivery($organization, $id, $revision)->sourceHead()
            ->where('status', 'pending')->whereRaw('available_at <= clock_timestamp() AND next_dispatch_at <= clock_timestamp()')
            ->update(['next_dispatch_at' => DB::raw("clock_timestamp() + interval '75 seconds'")]);

        if ($reserved !== 1) {
            return false;
        }

        DB::afterCommit(static function () use ($organization, $id, $revision): void {
            try {
                Bus::dispatch(new NormalizePreparedImport($organization, $id, $revision));
            } catch (Throwable) {
                Log::warning('normalization.dispatch_failed', [
                    'organization_id' => $organization, 'execution_id' => $id, 'work_revision' => $revision,
                ]);
            }
        });

        return true;
    }
}
