<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Reconciliation\Runs\RunStage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Reconciliation\RunFixture;

it('applies and rolls back additively over populated Phase 4.1 history and aborts blocked DDL atomically', function (): void {
    $migration = require database_path('migrations/2026_12_06_001400_create_reconciliation_runs.php');
    $findings = require database_path('migrations/2026_12_12_001500_create_reconciliation_findings.php');
    $financial = require database_path('migrations/2026_12_12_001600_commit_reconciliation_decisions.php');
    $execution = require database_path('migrations/2026_12_12_001700_queue_reconciliation_runs.php');
    $exceptions = require database_path('migrations/2026_12_16_002000_create_exception_investigation.php');
    DB::transaction($exceptions->down(...));
    DB::transaction($execution->down(...));
    DB::transaction($financial->down(...));
    DB::transaction($findings->down(...));
    DB::transaction($migration->down(...));
    try {
        $fixture = RunFixture::create();
        $fixture->publish($fixture->left->prepare("2026-09-17,1,USD,A,ref,,,,,,C\n"));
        $fixture->asMember(fn () => app(ManageConfigurations::class)->publishAndActivate(
            $fixture->actor, $fixture->configurationId, new MatchingPolicy(8, 2),
        ));

        $fingerprint = function (): string {
            $records = [];
            foreach (['data_sources', 'import_batches', 'import_rows', 'import_validations', 'normalization_executions',
                'financial_transactions', 'transaction_observations', 'reconciliation_configurations',
                'reconciliation_configuration_versions'] as $table) {
                $records[$table] = DB::table($table)->orderBy('id')->get()->all();
            }
            $records['purposes'] = DB::table('reconciliation_purposes')->orderBy('organization_id')->orderBy('purpose_code')->get()->all();

            return hash('sha256', json_encode($records, JSON_THROW_ON_ERROR));
        };
        expect(DB::table('financial_transactions')->count())->toBe(1)
            ->and(DB::table('reconciliation_configuration_versions')->count())->toBe(2);
        $before = $fingerprint();

        config(['database.connections.phase42_ddl_blocker' => config('database.connections.pgsql')]);
        $blocker = DB::connection('phase42_ddl_blocker');
        $blocker->beginTransaction();
        try {
            $blocker->statement('LOCK TABLE reconciliation_configurations IN ACCESS EXCLUSIVE MODE');
            try {
                DB::transaction(function () use ($migration): void {
                    DB::statement("SET LOCAL lock_timeout = '300ms'");
                    $migration->up();
                });
                $this->fail('Expected blocked DDL to fail.');
            } catch (QueryException $failure) {
                expect($failure->errorInfo[0])->toBe('55P03');
            }
            expect(Schema::hasTable('reconciliation_runs'))->toBeFalse();
        } finally {
            $blocker->rollBack();
            DB::purge('phase42_ddl_blocker');
        }

        DB::transaction($migration->up(...));
        DB::transaction($findings->up(...));
        DB::transaction($financial->up(...));
        DB::transaction($execution->up(...));
        $run = $fixture->admit();
        $fixture->asMember(function () use ($fixture, $run): void {
            $loader = app(LoadRunInputs::class);
            $loader->execute($fixture->actor, $run->id);
            expect($loader->execute($fixture->actor, $run->id)->stage)->toBe(RunStage::InputsLoaded)
                ->and(app(Runs::class)->inputs($fixture->actor, $run->id, RunSide::Left)[0]->reference)->toBe('ref');
        });
        expect(DB::table('pg_indexes')->where('indexname', 'reconciliation_run_records_page')->exists())->toBeTrue()
            ->and($fingerprint())->toBe($before);
        DB::transaction($execution->down(...));
        DB::transaction($financial->down(...));
        DB::transaction($findings->down(...));
        DB::transaction($migration->down(...));
        expect(Schema::hasTable('reconciliation_runs'))->toBeFalse()
            ->and(Schema::hasTable('reconciliation_run_records'))->toBeFalse()
            ->and($fingerprint())->toBe($before);
    } finally {
        if (! Schema::hasTable('reconciliation_runs')) {
            DB::transaction($migration->up(...));
        }
        if (! Schema::hasTable('reconciliation_run_findings')) {
            DB::transaction($findings->up(...));
        }
        if (! Schema::hasTable('reconciliation_matches')) {
            DB::transaction($financial->up(...));
        }
        if (! Schema::hasTable('reconciliation_run_executions')) {
            DB::transaction($execution->up(...));
        }
        DB::transaction($exceptions->up(...));
    }
});
