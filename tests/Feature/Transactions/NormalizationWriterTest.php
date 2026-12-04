<?php

declare(strict_types=1);

use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Enums\EligibilityReason;
use App\Modules\Transactions\Enums\ObservationOutcome;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Normalization\NormalizationClaim;
use App\Modules\Transactions\Normalization\NormalizationException;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Normalization\PreparedRow;
use App\Modules\Transactions\Normalization\WriteNormalizationOutcome;
use App\Modules\Transactions\Queries\PublishedTransactionEvidence;
use App\Modules\Transactions\Queries\PublishedTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Transactions\NormalizationFixture as NF;
use Tests\Fixtures\Transactions\PersistenceFixture as FX;

it('processes the overlapping export oracle in source admission order and publishes scoped holds and enrichment', function (): void {
    $source = NF::create();
    $a = $source->prepare(<<<'CSV'
        2026-12-04,150.2500,USD,NEW,reference-1,settlement-1,first description
        2026-12-04,5.00,USD,GROW,reference-1,settlement-1
        2026-12-04,10.00,USD,GE,reference-1,settlement-1
        2026-12-04,150.251,USD,DIE,reference-1,settlement-1
        2026-12-04,1.00,USD,,reference-1,settlement-1
        2026-12-04,0,USD,ZERO,reference-1,settlement-1
        CSV);
    $b = $source->prepare(<<<'CSV'
        2026-12-04,11.00,USD,GE,reference-1,settlement-1
        2026-12-04,5.000,USD,GROW,reference-1,settlement-1,,,-1.25
        2026-12-04,150.25,USD,NEW,reference-2,settlement-2,later description
        2026-12-04,150.25,USD,DIE,reference-1,settlement-1
        2026-12-04,150.25,USD,DISTINCT,reference-1,settlement-1
        2026-12-04,1.00,USD,POST,reference-1,settlement-1
        2026-12-04,1.00,USD,,reference-1,settlement-1
        CSV);
    $c = $source->prepare(<<<'CSV'
        2026-12-04,5.00,USD,GROW,reference-1,settlement-1,,,-1.50
        2026-12-04,1.001,USD,POST,reference-1,settlement-1
        2026-12-04,150.25,USD,NEW,reference-1,settlement-1
        2026-12-04,10.00,USD,GE,reference-1,settlement-1
        CSV);
    $first = $source->claim($a, 1);
    $third = $source->claim($c, 3);
    $second = $source->claim($b, 2);
    $query = app(PublishedTransactionEvidence::class);
    expect(fn () => $source->write($third, $source->rows($c)[0]))->toThrow(NormalizationException::class)
        ->and(fn () => $source->write($second, $source->rows($b)[0]))->toThrow(NormalizationException::class);

    [$new, $grow, $ge, $dieRejection, $fallback, $zero] = $source->writeAll($first, $source->rows($a));
    expect($dieRejection->outcome)->toBe(ObservationOutcome::Rejected)
        ->and($query->find($a->organization_id, $ge->transactionId))->toBeNull();
    FX::publish($first->executionId, 7, materialized: 5, rejected: 1);

    [$geConflict, $enrichment, $newObservation, $die, $distinct, $post, $lateFallback] = $source->writeAll($second, $source->rows($b));
    expect($geConflict->issues)->toBe(['primary_amount_mismatch'])
        ->and($enrichment->outcome)->toBe(ObservationOutcome::Observed)
        ->and($newObservation->transactionId)->toBe($new->transactionId)
        ->and($distinct->transactionId)->not->toBe($new->transactionId)
        ->and($lateFallback->transactionId)->not->toBe($fallback->transactionId)
        ->and($query->find($a->organization_id, $ge->transactionId)->isEligible())->toBeTrue()
        ->and($query->find($a->organization_id, $grow->transactionId)->components)->toBe([])
        ->and($query->find($a->organization_id, $new->transactionId)->reference->value())->toBe('reference-1');

    FX::publish($second->executionId, 8, materialized: 4, observed: 2, conflict: 1);
    $enriched = $query->find($a->organization_id, $grow->transactionId);
    expect($enriched->components['fee']->value->minorUnits())->toBe(-125)
        ->and($enriched->components['fee']->observationId)->toBe($enrichment->observationId)
        ->and($query->find($a->organization_id, $ge->transactionId)->ineligibility)->toBe([EligibilityReason::PublishedConflict])
        ->and($query->find($a->organization_id, $die->transactionId)->ineligibility)->toBe([EligibilityReason::PublishedTrustedKeyRejection]);
    $ambiguous = $query->find($a->organization_id, $new->transactionId, includeDescription: true);
    expect($ambiguous->reference->isAmbiguous())->toBeTrue()
        ->and($ambiguous->reference->value())->toBeNull()
        ->and($ambiguous->settlementReference->isAmbiguous())->toBeTrue()
        ->and($ambiguous->description->observationId)->toBe($new->observationId)
        ->and($ambiguous->description->value)->toBe('first description')
        ->and($query->find($a->organization_id, $new->transactionId)->description)->toBeNull();

    [$feeConflict, $postRejection, $equivalent, $heldButEquivalent] = $source->writeAll($third, $source->rows($c));
    expect($feeConflict->issues)->toBe(['fee_mismatch'])
        ->and($postRejection->issues)->toBe(['excess_precision'])
        ->and($equivalent->outcome)->toBe(ObservationOutcome::Observed)
        ->and($heldButEquivalent->outcome)->toBe(ObservationOutcome::Observed)
        ->and($query->find($a->organization_id, $post->transactionId)->isEligible())->toBeTrue();
    FX::publish($third->executionId, 5, observed: 2, conflict: 1, rejected: 1);

    foreach ([NF::create(true, $source), NF::create()] as $independent) {
        $batch = $independent->prepare("2026-12-04,10.00,USD,GE,reference-1,settlement-1\n");
        $claim = $independent->claim($batch, 1);
        $different = $independent->write($claim, $independent->rows($batch)[0]);
        FX::publish($claim->executionId, 2, materialized: 1);
        expect($different->transactionId)->not->toBe($ge->transactionId)
            ->and($query->find($batch->organization_id, $different->transactionId)->isEligible())->toBeTrue();
    }

    $catalog = new CurrencyCatalog;
    $held = 0;
    $eligible = 0;
    $published = app(PublishedTransactions::class);
    foreach (DB::table('financial_transactions')->get(['organization_id', 'id']) as $record) {
        $projection = $query->find($record->organization_id, $record->id);
        $held += (int) (in_array(EligibilityReason::PublishedConflict, $projection->ineligibility, true)
            || in_array(EligibilityReason::PublishedTrustedKeyRejection, $projection->ineligibility, true));
        $eligible += (int) $projection->isEligible();
    }
    expect([
        'transactions' => DB::table('financial_transactions')->count(),
        'materialized' => DB::table('transaction_observations')->where('outcome', 'materialized')->count(),
        'observed' => DB::table('transaction_observations')->where('outcome', 'observed')->count(),
        'conflict' => DB::table('transaction_observations')->where('outcome', 'conflict')->count(),
        'rejected' => DB::table('transaction_observations')->where('outcome', 'rejected')->count(),
        'held' => $held, 'eligible' => $eligible,
    ])->toBe(['transactions' => 11, 'materialized' => 11, 'observed' => 4, 'conflict' => 2, 'rejected' => 2, 'held' => 4, 'eligible' => 4])
        ->and($published->find($a->organization_id, $ge->transactionId)->primaryAmount($catalog)->minorUnits())->toBe(1000)
        ->and($query->find($a->organization_id, $ge->transactionId)->ineligibility)->toBe([EligibilityReason::PublishedConflict])
        ->and($query->find($a->organization_id, $zero->transactionId)->ineligibility)->toBe([EligibilityReason::ZeroAmount])
        ->and($query->find($a->organization_id, $fallback->transactionId)->ineligibility)->toBe([EligibilityReason::RowIdentity]);
});

it('rejects stale, wrong and expired claims, replays exact evidence and composes with page rollback', function (): void {
    $source = NF::create();
    $batch = $source->prepare("2026-12-04,10,USD,ABC\n2026-12-04,11,USD,DEF\n");
    $claim = $source->claim($batch, 1);
    [$first, $second] = $source->rows($batch);

    foreach ([
        new NormalizationClaim($claim->pin, $claim->executionId, 2, $claim->token),
        new NormalizationClaim($claim->pin, $claim->executionId, 1, (string) Str::uuid()),
        new NormalizationClaim($claim->pin, $claim->executionId + 99, 1, $claim->token),
    ] as $invalid) {
        expect(fn () => $source->write($invalid, $first))->toThrow(NormalizationException::class);
    }
    expect(fn () => $source->write($claim, new PreparedRow($first->pin, $first->id, $second->position, $first->values)))
        ->toThrow(NormalizationException::class);
    $foreign = NF::create();
    expect(fn () => app(TenantContext::class)->runForOrganization($foreign->fixture->source->organization_id,
        fn () => app(WriteNormalizationOutcome::class)->write($claim, $first)))->toThrow(NormalizationException::class);

    DB::table('normalization_executions')->where('id', $claim->executionId)->update(['lease_until' => DB::raw("clock_timestamp() - interval '1 minute'")]);
    expect(fn () => $source->write($claim, $first))->toThrow(NormalizationException::class);
    DB::table('normalization_executions')->where('id', $claim->executionId)->update(['lease_until' => DB::raw("clock_timestamp() + interval '10 minutes'")]);

    $saved = $source->write($claim, $first);
    expect($source->write($claim, $first))->toEqual($saved)
        ->and(fn () => $source->write($claim, new PreparedRow($first->pin, $first->id, $first->position, [...$first->values, 'amount' => '99'])))
        ->toThrow(NormalizationException::class);

    expect(fn () => DB::transaction(function () use ($source, $claim, $second): void {
        $source->write($claim, $second);
        throw new RuntimeException('synthetic page rollback');
    }))->toThrow(RuntimeException::class, 'synthetic page rollback');

    expect(DB::table('financial_transactions')->count())->toBe(1)
        ->and(DB::table('transaction_observations')->count())->toBe(1)
        ->and(DB::table('financial_transactions')->sole()->created_from_observation_id)->toBe($saved->observationId);
});

it('respects zero direction and instant enrichment without including provisional or issue evidence', function (): void {
    $source = NF::create();
    $initial = $source->prepare("2026-12-04,0,USD,Z\n");
    $first = $source->claim($initial, 1);
    $zero = $source->write($first, $source->rows($initial)[0]);
    FX::publish($first->executionId, 2, materialized: 1);
    $format = 'Y-m-d\TH:i:sP';

    $second = $source->prepare("2026-12-04T01:00:00+02:00,0,USD,Z,,,,,,,D\n", dateFormat: $format);
    $next = $source->claim($second, 2);
    $known = $source->write($next, $source->rows($second)[0]);
    expect($known->outcome)->toBe(ObservationOutcome::Observed)
        ->and(app(PublishedTransactionEvidence::class)->find($initial->organization_id, $zero->transactionId)->instant)->toBeNull();
    FX::publish($next->executionId, 2, observed: 1);

    $equal = $source->prepare("2026-12-04T02:00:00+03:00,0,USD,Z,,,,,,,D\n", dateFormat: $format);
    $same = $source->claim($equal, 3);
    expect($source->write($same, $source->rows($equal)[0])->outcome)->toBe(ObservationOutcome::Observed);
    FX::publish($same->executionId, 2, observed: 1);

    $different = $source->prepare("2026-12-03T23:00:00+00:00,0,USD,Z,,,,,,,C\n", dateFormat: $format);
    $conflict = $source->claim($different, 4);
    $differentRow = $source->rows($different)[0];
    $result = $source->write($conflict, $differentRow);
    expect($result->issues)->toBe(['direction_mismatch', 'date_mismatch'])
        ->and($source->write($conflict, $differentRow))->toEqual($result);
    $query = app(PublishedTransactionEvidence::class);
    $projection = $query->find($initial->organization_id, $zero->transactionId);
    expect($projection->instant->value)->toBe('2026-12-03T23:00:00Z')
        ->and($projection->instant->offsetSeconds)->toBe(7200)
        ->and($projection->instant->observationId)->toBe($known->observationId)
        ->and($projection->instantAmbiguous)->toBeFalse()
        ->and($projection->ineligibility)->toBe([EligibilityReason::ZeroAmount])
        ->and(app(PublishedTransactions::class)->find($initial->organization_id, $zero->transactionId)->direction)->toBeNull();

    FX::fail($conflict->executionId);
    expect($query->find($initial->organization_id, $zero->transactionId)->ineligibility)->toBe([EligibilityReason::ZeroAmount]);
});

it('does not collapse row-only records, and excludes provisional same-source history', function (): void {
    $source = NF::create(false);
    $rowOnly = $source->prepare("2026-12-04,1,USD,identical,R,S\n2026-12-04,1,USD,identical,R,S\n2026-12-04,1.001,USD,identical,R,S\n", stable: false);
    $claim = $source->claim($rowOnly, 1);
    [$one, $two, $rejected] = $source->writeAll($claim, $source->rows($rowOnly));
    FX::publish($claim->executionId, 4, materialized: 2, rejected: 1);
    expect($one->transactionId)->not->toBe($two->transactionId)
        ->and(DB::table('financial_transactions')->whereNotNull('stable_external_id')->count())->toBe(0)
        ->and(DB::table('transaction_observations')->where('id', $rejected->observationId)->value('rejected_external_id'))->toBeNull()
        ->and(app(PublishedTransactionEvidence::class)->find($rowOnly->organization_id, $one->transactionId)->ineligibility)->toBe([EligibilityReason::RowIdentity]);

    $stable = NF::create();
    $before = $stable->prepare("2026-12-04,1,USD,A\n");
    $after = $stable->prepare("2026-12-04,1,USD,A\n2026-12-04,2,USD,B\n");
    $early = $stable->claim($before, 1);
    $later = $stable->claim($after, 2);
    FX::materialize($after, $later->executionId, facts: ['stable_external_id' => 'A']);
    expect(fn () => $stable->write($early, $stable->rows($before)[0]))->toThrow(NormalizationException::class);
});

it('fails safely for missing pinned rule and catalog versions without persisting outcomes', function (): void {
    foreach (['normalizer_version' => 'normalizer_unavailable', 'catalog_version' => 'catalog_unavailable'] as $version => $failure) {
        $fixture = NF::create();
        $batch = $fixture->prepare("2026-12-04,1,USD,KEY\n");
        $claim = $fixture->claim($batch, 1, [$version => 99]);
        expect(fn () => $fixture->write($claim, $fixture->rows($batch)[0]))->toThrow(NormalizationException::class, $failure);
    }
    expect(DB::table('financial_transactions')->count())->toBe(0)
        ->and(DB::table('transaction_observations')->count())->toBe(0);
});

it('rechecks an independently committed stable-key winner under READ COMMITTED', function (): void {
    $fixture = NF::create();
    $earlier = $fixture->prepare("2026-12-04,1,USD,KEY,first\n");
    $later = $fixture->prepare("2026-12-04,1,USD,KEY,later\n");
    $claim = $fixture->claim($later, 2);
    $contender = new Process([
        PHP_BINARY, base_path('tests/Fixtures/Transactions/write-normalization-row.php'), (string) $fixture->fixture->actor->id,
        (string) $later->organization_id, (string) $later->id, (string) $claim->executionId,
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test', 'DB_URL' => ''], timeout: 20);

    try {
        $winner = DB::transaction(function () use ($fixture, $earlier, $contender): int {
            // The competing database insert deliberately bypasses the writer's source lock to exercise the index backstop.
            $otherExecution = $fixture->fixture->execution($earlier);
            [$id] = FX::materialize($earlier, $otherExecution, facts: ['stable_external_id' => 'KEY']);
            FX::publish($otherExecution, 2, materialized: 1);

            $contender->start();
            $deadline = microtime(true) + 8;
            do {
                DB::statement('SELECT pg_stat_clear_snapshot()');
                $waitingOnInsert = (bool) DB::scalar(<<<'SQL'
                    SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE application_name = 'phase33_identity_contender'
                        AND wait_event_type = 'Lock' AND query LIKE 'INSERT INTO financial_transactions%')
                    SQL);
                if ($waitingOnInsert) {
                    break;
                }
                usleep(25000);
            } while ($contender->isRunning() && microtime(true) < $deadline);
            expect($waitingOnInsert)->toBeTrue($contender->getErrorOutput());

            return $id;
        });

        expect($contender->wait())->toBe(0, $contender->getErrorOutput())
            ->and(json_decode($contender->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe(['id' => $winner, 'outcome' => 'observed']);
        $this->assertDatabaseCount('financial_transactions', 1);
        $this->assertDatabaseCount('transaction_observations', 2);
    } finally {
        $contender->stop(0);
    }
});

it('compares enrichment in active row order and keeps independent hold reasons distinct', function (): void {
    $fixture = NF::create();
    $initial = $fixture->prepare("2026-12-04,0,USD,KEY\n");
    $first = $fixture->claim($initial, 1);
    $transaction = $fixture->write($first, $fixture->rows($initial)[0])->transactionId;
    FX::publish($first->executionId, 2, materialized: 1);

    $later = $fixture->prepare("2026-12-04,0,USD,KEY,,,,,-1.25\n2026-12-04,0,USD,OTHER,,,,,-1.2500\n2026-12-04,0,USD,THIRD,,,,,-1.50\n");
    $next = $fixture->claim($later, 2);
    [$enrichment, $same, $different] = $fixture->rows($later);
    // Synthetic interpreted input exercises defensive current-execution history.
    // The historical evaluator blocks repeated declared IDs in a real Prepared export.
    $equivalent = new PreparedRow($same->pin, $same->id, $same->position, [...$same->values, 'external_id' => 'KEY']);
    $changed = new PreparedRow($different->pin, $different->id, $different->position, [...$different->values, 'external_id' => 'KEY']);
    [$accepted, $repeated, $conflict] = $fixture->writeAll($next, [$enrichment, $equivalent, $changed]);
    expect($repeated->outcome)->toBe(ObservationOutcome::Observed)
        ->and($conflict->issues)->toBe(['fee_mismatch'])
        ->and($fixture->write($next, $equivalent))->toEqual($repeated)
        ->and($fixture->write($next, $changed))->toEqual($conflict);
    FX::publish($next->executionId, 4, observed: 2, conflict: 1);

    $bad = $fixture->prepare("2026-12-04,0.001,USD,KEY\n");
    $third = $fixture->claim($bad, 3);
    $fixture->write($third, $fixture->rows($bad)[0]);
    FX::publish($third->executionId, 2, rejected: 1);

    $evidence = app(PublishedTransactionEvidence::class)->find($initial->organization_id, $transaction);
    expect($evidence->ineligibility)->toBe([
        EligibilityReason::PublishedConflict, EligibilityReason::PublishedTrustedKeyRejection, EligibilityReason::ZeroAmount,
    ])->and($evidence->components['fee']->observationId)->toBe($accepted->observationId);
});

it('uses the existing identity, accepted-history and rejected-key PostgreSQL indexes', function (): void {
    $fixture = NF::create();
    $batch = $fixture->prepare("2026-12-04,1,USD,KEY\n");
    $claim = $fixture->claim($batch, 1);
    $outcome = $fixture->write($claim, $fixture->rows($batch)[0]);
    FX::publish($claim->executionId, 2, materialized: 1);

    DB::transaction(function () use ($batch, $outcome): void {
        // The tiny fixture favors sequential scans by cost. Verify the indexed paths are available.
        DB::statement('SET LOCAL enable_seqscan = off');
        $scope = [$batch->organization_id, $batch->data_source_id];
        $plans = [
            [<<<'SQL'
                SELECT id FROM financial_transactions WHERE organization_id = ? AND data_source_id = ? AND stable_external_id = ?
                SQL, [...$scope, 'KEY'], 'transaction_stable_external_key'],
            [<<<'SQL'
                SELECT o.fee_minor FROM transaction_observations o
                JOIN normalization_executions e ON e.organization_id = o.organization_id AND e.data_source_id = o.data_source_id
                    AND e.id = o.normalization_execution_id
                JOIN import_rows r ON r.organization_id = o.organization_id AND r.import_batch_id = o.import_batch_id
                    AND r.processing_revision = o.parsing_revision AND r.id = o.import_row_id
                WHERE o.organization_id = ? AND o.data_source_id = ? AND o.financial_transaction_id = ?
                    AND o.outcome IN ('materialized', 'observed') AND e.status IN ('completed', 'completed_with_issues')
                    AND o.fee_minor IS NOT NULL
                ORDER BY e.source_sequence, r.source_position LIMIT 1
                SQL, [...$scope, $outcome->transactionId], 'Limit'],
            [<<<'SQL'
                SELECT fee_minor FROM transaction_observations
                WHERE organization_id = ? AND data_source_id = ? AND financial_transaction_id = ? AND outcome = 'observed'
                ORDER BY id LIMIT 1
                SQL, [...$scope, $outcome->transactionId], 'observation_transaction_outcomes'],
            [<<<'SQL'
                SELECT 1 FROM transaction_observations WHERE organization_id = ? AND data_source_id = ? AND rejected_external_id = ?
                SQL, [...$scope, 'KEY'], 'observation_rejected_identity'],
        ];

        foreach ($plans as [$sql, $bindings, $index]) {
            $plan = DB::select('EXPLAIN (COSTS OFF) '.$sql, $bindings);
            $description = implode("\n", array_column($plan, 'QUERY PLAN'));
            expect($description)->toContain($index);
        }
    });
});

it('retains a safe SQLSTATE for serialization failure and rolls back both records', function (): void {
    $fixture = NF::create();
    $batch = $fixture->prepare("2026-12-04,1,USD,KEY\n");
    $claim = $fixture->claim($batch, 1);
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION pg_temp.phase33_reject_observation() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            RAISE EXCEPTION 'private synthetic evidence' USING ERRCODE = '40001';
        END;
        $$;
        CREATE TRIGGER phase33_reject_observation BEFORE INSERT ON transaction_observations
            FOR EACH ROW EXECUTE FUNCTION pg_temp.phase33_reject_observation();
        SQL);
    try {
        $fixture->write($claim, $fixture->rows($batch)[0]);
        $this->fail('The row must fail and roll back.');
    } catch (NormalizationStorageException $failure) {
        expect($failure->sqlState)->toBe('40001')
            ->and($failure->getMessage())->toBe('transaction_storage_failure')
            ->and($failure->getPrevious())->toBeNull();
        $this->assertDatabaseCount('financial_transactions', 0);
        $this->assertDatabaseCount('transaction_observations', 0);
    } finally {
        DB::statement('DROP TRIGGER phase33_reject_observation ON transaction_observations');
    }
});
