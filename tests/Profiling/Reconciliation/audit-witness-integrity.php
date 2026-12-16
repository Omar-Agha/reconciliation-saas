<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Tenancy\Actions\CreateOrganization;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Reconciliation\ApplyFixture;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, (string) $error.PHP_EOL);
    exit(1);
});
require __DIR__.'/target.php';
require __DIR__.'/audit-witness-prototype.php';

$variant = $argv[1] ?? '';
if ($variant !== 'installed') {
    DB::unprepared(auditWitnessDefinition($variant));
}
$fixture = ApplyFixture::pair(2);
$run = ApplyFixture::evaluated($fixture);
ApplyFixture::step($fixture, $run);
$otherActor = User::factory()->create();
$otherOrganization = app(CreateOrganization::class)->execute($otherActor, 'Foreign audit witness');

DB::unprepared(<<<'SQL'
    CREATE FUNCTION pg_temp.profiling_invalid_audit() RETURNS trigger LANGUAGE plpgsql AS $$
    DECLARE fault text := current_setting('profiling.audit_fault', true);
    BEGIN
        IF coalesce(fault, '') = '' OR NEW.metadata->>'allocation_revision' <> '2' THEN
            RETURN NEW;
        END IF;
        CASE fault
            WHEN 'missing' THEN RETURN NULL;
            WHEN 'actor' THEN NEW.actor_user_id := current_setting('profiling.other_actor')::bigint;
            WHEN 'organization' THEN NEW.organization_id := current_setting('profiling.other_organization')::bigint;
            WHEN 'action' THEN NEW.action := 'profiling.incorrect_action';
            WHEN 'target' THEN NEW.target_id := NEW.target_id || '0';
            WHEN 'type' THEN NEW.target_type := 'SyntheticIncorrectTarget';
            WHEN 'wrong_revision' THEN NEW.metadata := jsonb_set(NEW.metadata, '{allocation_revision}', '1');
            ELSE NEW.metadata := NEW.metadata - split_part(fault, ':', 2);
        END CASE;
        RETURN NEW;
    END;
    $$;
    CREATE TRIGGER profiling_invalid_audit BEFORE INSERT ON audit_events FOR EACH ROW
        WHEN (NEW.action = 'reconciliation.match.accepted') EXECUTE FUNCTION pg_temp.profiling_invalid_audit();
    SQL);

$snapshot = static fn (): string => DB::scalar(<<<'SQL'
    SELECT jsonb_build_array(
        (SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM reconciliation_matches t),
        (SELECT jsonb_agg(to_jsonb(t) ORDER BY organization_id, match_id, side) FROM reconciliation_match_participants t),
        (SELECT jsonb_agg(to_jsonb(t) ORDER BY organization_id, purpose_code) FROM reconciliation_purposes t),
        (SELECT jsonb_agg(to_jsonb(t) ORDER BY organization_id, run_id, transaction_id) FROM reconciliation_run_findings t),
        (SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM reconciliation_runs t),
        (SELECT jsonb_agg(to_jsonb(t) ORDER BY organization_id, run_id) FROM reconciliation_run_executions t),
        (SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM audit_events t)
    )::text
    SQL);
$before = $snapshot();
$keys = ['run_id', 'purpose_code', 'left_transaction_id', 'right_transaction_id', 'allocation_revision',
    'configuration_version_id', 'strategy_version', 'engine_version', 'outcome'];
$faults = ['missing', 'actor', 'organization', 'action', 'target', 'type', 'wrong_revision',
    ...array_map(static fn (string $key): string => 'metadata:'.$key, $keys)];

foreach ($faults as $fault) {
    DB::beginTransaction();
    try {
        DB::selectOne(<<<'SQL'
            SELECT set_config('profiling.audit_fault', ?, true), set_config('profiling.other_actor', ?, true),
                   set_config('profiling.other_organization', ?, true)
            SQL, [$fault, (string) $otherActor->id, (string) $otherOrganization->id]);
        $page = ApplyFixture::step($fixture, $run);
        if ($page->run->acceptedCount !== 2 || $page->run->appliedLeft !== 2 || DB::table('reconciliation_match_participants')->count() !== 4) {
            throw new RuntimeException('Expected both financial decisions and all claims before COMMIT.');
        }
        try {
            DB::commit();
            throw new RuntimeException('COMMIT accepted an invalid audit witness.');
        } catch (PDOException $error) {
            if ($error->getCode() !== '23514' || ! str_contains($error->getMessage(), 'Authoritative reconciliation requires both claims, revision, audit and checkpoint')) {
                throw $error;
            }
        }
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
    if ($snapshot() !== $before) {
        throw new RuntimeException('A failed COMMIT changed durable financial state.');
    }
    echo json_encode(['fault' => $fault, 'sqlstate' => '23514', 'rolled_back' => true], JSON_THROW_ON_ERROR).PHP_EOL;
}

$retry = ApplyFixture::step($fixture, $run);
if ($retry->run->acceptedCount !== 2 || $retry->run->appliedLeft !== 2
    || DB::table('reconciliation_match_participants')->count() !== 4
    || DB::table('audit_events')->where('action', 'reconciliation.match.accepted')->count() !== 2) {
    throw new RuntimeException('A valid retry did not commit exactly two audited decisions.');
}
echo json_encode(['retry_accepted' => 2, 'claims' => 4, 'audits' => 2], JSON_THROW_ON_ERROR).PHP_EOL;
