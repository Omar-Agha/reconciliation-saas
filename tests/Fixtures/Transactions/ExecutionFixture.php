<?php

declare(strict_types=1);

namespace Tests\Fixtures\Transactions;

use App\Models\User;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Actions\RunNormalization;
use App\Modules\Transactions\Actions\StartNormalization;
use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use App\Modules\Transactions\Models\NormalizationExecution;
use App\Modules\Transactions\Queries\NormalizationProgress;
use Illuminate\Support\Facades\DB;

final class ExecutionFixture
{
    public static function start(ImportBatch $batch, User $actor, bool $stable = false, ?int $validation = null): NormalizationProgress
    {
        return app(TenantContext::class)->runForMember($actor, $batch->organization_id,
            fn () => app(StartNormalization::class)->execute(
                $actor, $batch->data_source_id, $batch->id, $validation ?? $batch->current_validation_id, $stable,
            ));
    }

    public static function deliver(int $organizationId, int $executionId, int $revision = 1): void
    {
        $job = new NormalizePreparedImport($organizationId, $executionId, $revision);
        $job->middleware()[0]->handle($job, fn () => $job->handle(app(RunNormalization::class)));
    }

    public static function execution(int $id): NormalizationExecution
    {
        return NormalizationExecution::query()->findOrFail($id);
    }

    public static function makeDue(int $id): void
    {
        DB::table('normalization_executions')->where('id', $id)->update([
            'available_at' => DB::raw("clock_timestamp() - interval '1 second'"),
            'next_dispatch_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
    }

    public static function auditCount(string $action, int $executionId): int
    {
        return DB::table('audit_events')->where('action', 'normalization.'.$action)->where('target_id', (string) $executionId)->count();
    }
}
