<?php

declare(strict_types=1);

use App\Modules\DataSources\Models\DataSource;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Policy\SourceRole;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Transactions\ExecutionFixture;
use Tests\Fixtures\Transactions\PersistenceFixture;

it('applies and rolls back additively against populated published evidence and rolls back blocked DDL', function (): void {
    $migration = require database_path('migrations/2026_12_06_001300_create_reconciliation_configuration.php');
    $runs = require database_path('migrations/2026_12_06_001400_create_reconciliation_runs.php');
    $findings = require database_path('migrations/2026_12_12_001500_create_reconciliation_findings.php');
    $financial = require database_path('migrations/2026_12_12_001600_commit_reconciliation_decisions.php');
    $execution = require database_path('migrations/2026_12_12_001700_queue_reconciliation_runs.php');
    $exceptions = require database_path('migrations/2026_12_16_002000_create_exception_investigation.php');
    DB::transaction($exceptions->down(...));
    DB::transaction($execution->down(...));
    DB::transaction($financial->down(...));
    DB::transaction($findings->down(...));
    DB::transaction($runs->down(...));
    DB::transaction($migration->down(...));
    try {
        $fixture = PersistenceFixture::create(false);
        $batch = $fixture->prepare('phase41-migration', 2, stable: false);
        $request = ExecutionFixture::start($batch, $fixture->actor);
        ExecutionFixture::deliver($batch->organization_id, $request->id);
        $provider = DataSource::factory()->create(['organization_id' => $batch->organization_id]);

        $fingerprint = function (): string {
            $records = [];
            foreach (['data_sources', 'import_batches', 'import_rows', 'import_validations', 'normalization_executions', 'financial_transactions', 'transaction_observations'] as $table) {
                $records[$table] = DB::table($table)->orderBy('id')->get()->all();
            }

            return hash('sha256', json_encode($records, JSON_THROW_ON_ERROR));
        };
        expect(DB::table('financial_transactions')->count())->toBe(2)
            ->and(DB::table('transaction_observations')->count())->toBe(2);
        $baseline = $fingerprint();

        config(['database.connections.phase41_blocker' => config('database.connections.pgsql')]);
        $blocker = DB::connection('phase41_blocker');
        $blocker->beginTransaction();
        try {
            $blocker->statement('LOCK TABLE data_sources IN ACCESS EXCLUSIVE MODE');
            try {
                DB::transaction(function () use ($migration): void {
                    DB::statement("SET LOCAL lock_timeout = '300ms'");
                    $migration->up();
                });
                $this->fail('Expected the source-table lock to block additive DDL.');
            } catch (QueryException $failure) {
                expect($failure->errorInfo[0])->toBe('55P03');
            }
            expect(Schema::hasTable('reconciliation_purposes'))->toBeFalse();
        } finally {
            $blocker->rollBack();
            DB::purge('phase41_blocker');
        }

        DB::transaction($migration->up(...));
        $structure = DB::table('pg_indexes')->where('schemaname', 'public')->where('tablename', 'reconciliation_configurations')
            ->pluck('indexname')->all();
        expect($structure)->toContain('reconciliation_configuration_pair_unique', 'reconciliation_configuration_left_source');
        app(TenantContext::class)->runForMember($fixture->actor, $batch->organization_id, function () use ($fixture, $provider): void {
            $manage = app(ManageConfigurations::class);
            $id = $manage->createDraft($fixture->actor, 'Populated collection', ReconciliationPurpose::OrderCollection,
                $fixture->source->id, SourceRole::Orders, $provider->id, SourceRole::PaymentProvider, true);
            $manage->publishAndActivate($fixture->actor, $id, new MatchingPolicy(8));
            $manage->archive($fixture->actor, $id);
            $manage->reactivate($fixture->actor, $id);
        });
        expect($fingerprint())->toBe($baseline);
        DB::transaction($migration->down(...));
        expect(Schema::hasTable('reconciliation_configurations'))->toBeFalse()
            ->and($fingerprint())->toBe($baseline);
    } finally {
        if (! Schema::hasTable('reconciliation_configurations')) {
            DB::transaction($migration->up(...));
        }
        DB::transaction($runs->up(...));
        DB::transaction($findings->up(...));
        DB::transaction($financial->up(...));
        DB::transaction($execution->up(...));
        DB::transaction($exceptions->up(...));
    }
});
