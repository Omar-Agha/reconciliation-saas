<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Runs\MatchingStage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Reconciliation\RunFixture;

it('applies and rolls back only derived matching state over populated historical inputs and aborts blocked DDL', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->publish($fixture->left->prepare("2026-09-17,1,USD,L,Ref,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,1,USD,R,Ref,,,,,,C\n"));
    $run = $fixture->admit();
    $fixture->asMember(function () use ($fixture, $run): void {
        app(LoadRunInputs::class)->execute($fixture->actor, $run->id);
        app(LoadRunInputs::class)->execute($fixture->actor, $run->id);
    });

    $migration = require database_path('migrations/2026_12_12_001500_create_reconciliation_findings.php');
    $financial = require database_path('migrations/2026_12_12_001600_commit_reconciliation_decisions.php');
    $execution = require database_path('migrations/2026_12_12_001700_queue_reconciliation_runs.php');
    $exceptions = require database_path('migrations/2026_12_16_002000_create_exception_investigation.php');
    DB::transaction($exceptions->down(...));
    DB::transaction($execution->down(...));
    DB::transaction($financial->down(...));
    DB::transaction($migration->down(...));
    try {
        $digest = static function (): string {
            $data = [];
            foreach (['import_batches', 'import_rows', 'import_validations', 'normalization_executions', 'financial_transactions',
                'transaction_observations', 'reconciliation_configurations', 'reconciliation_configuration_versions', 'reconciliation_runs'] as $table) {
                $data[$table] = DB::table($table)->orderBy('id')->get()->all();
            }
            $data['inputs'] = DB::table('reconciliation_run_records')->orderBy('transaction_id')->get()->all();
            $data['purposes'] = DB::table('reconciliation_purposes')->orderBy('organization_id')->orderBy('purpose_code')->get()->all();

            return hash('sha256', serialize($data));
        };
        $before = $digest();
        config(['database.connections.phase43_ddl_blocker' => config('database.connections.pgsql')]);
        $blocker = DB::connection('phase43_ddl_blocker');
        $blocker->beginTransaction();
        try {
            $blocker->statement('LOCK TABLE reconciliation_runs IN ACCESS EXCLUSIVE MODE');
            try {
                DB::transaction(function () use ($migration): void {
                    DB::statement("SET LOCAL lock_timeout = '300ms'");
                    $migration->up();
                });
                $this->fail('Expected matching DDL to fail under the run-table lock.');
            } catch (QueryException $failure) {
                expect($failure->errorInfo[0])->toBe('55P03');
            }
            expect(DB::table('pg_indexes')->where('indexname', 'observation_accepted_reference_probe')->exists())->toBeFalse()
                ->and(Schema::hasTable('reconciliation_run_findings'))->toBeFalse();
        } finally {
            $blocker->rollBack();
            DB::purge('phase43_ddl_blocker');
        }

        DB::transaction($migration->up(...));
        DB::transaction($financial->up(...));
        DB::transaction($execution->up(...));
        $fixture->asMember(function () use ($fixture, $run): void {
            $advance = app(AdvanceMatching::class);
            for ($step = 0; $step < 5; $step++) {
                $result = $advance->execute($fixture->actor, $run->id);
            }
            expect($result->matchingStage)->toBe(MatchingStage::Evaluated);
        });
        expect(DB::table('reconciliation_run_findings')->where('outcome', 'proposal')->count())->toBe(2);

        DB::transaction($execution->down(...));
        DB::transaction($financial->down(...));
        DB::transaction($migration->down(...));
        expect(Schema::hasTable('reconciliation_run_findings'))->toBeFalse()
            ->and($digest())->toBe($before);
    } finally {
        if (! Schema::hasTable('reconciliation_run_findings')) {
            DB::transaction($migration->up(...));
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
