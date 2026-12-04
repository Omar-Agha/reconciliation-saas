<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Transactions\PersistenceFixture as FX;

it('commits the cycle once and rolls back both halves together', function (): void {
    $fixture = FX::create();
    $batch = $fixture->prepare('cycle', 2);
    $execution = $fixture->execution($batch);
    $pdo = DB::connection()->getPdo();

    expect(DB::transactionLevel())->toBe(0)->and($pdo->inTransaction())->toBeFalse();
    [$transaction, $origin] = FX::materialize($batch, $execution);
    expect($pdo->inTransaction())->toBeFalse()
        ->and(DB::table('transaction_observations')->where('id', $origin)->value('financial_transaction_id'))->toBe($transaction)
        ->and(DB::table('financial_transactions')->where('id', $transaction)->value('created_from_observation_id'))->toBe($origin);

    try {
        $pdo->beginTransaction();
        $rolledBackOrigin = FX::reserveObservation();
        $rolledBackTransaction = DB::table('financial_transactions')->insertGetId(FX::transactionData($batch, $execution, $rolledBackOrigin));
        DB::table('transaction_observations')->insert([
            ...FX::observationData($batch, $execution, 1),
            'id' => $rolledBackOrigin, 'financial_transaction_id' => $rolledBackTransaction, 'outcome' => 'materialized', 'issue_codes' => '{}',
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $pdo->rollBack();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    expect(DB::table('transaction_observations')->where('id', $rolledBackOrigin)->exists())->toBeFalse()
        ->and(DB::table('financial_transactions')->where('id', $rolledBackTransaction)->exists())->toBeFalse();

    try {
        $pdo->beginTransaction();
        DB::table('transaction_observations')->insert([
            ...FX::observationData($batch, $execution, 1),
            'financial_transaction_id' => $transaction, 'outcome' => 'materialized', 'issue_codes' => '{}',
        ]);
        $this->fail('The unique origin index must reject a second materialization before commit.');
    } catch (PDOException $exception) {
        expect((string) $exception->getCode())->toBe('23505');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
});

it('rejects missing and inexact origins at genuine PostgreSQL commit', function (): void {
    $fixture = FX::create();
    $batch = $fixture->prepare('deferred', 2);
    $execution = $fixture->execution($batch);
    [$existing, $existingOrigin] = FX::materialize($batch, $execution);

    $sameSource = $fixture->prepare('different-execution');
    $sameSourceExecution = $fixture->execution($sameSource, 2);
    $otherSource = FX::create(sameTenantAs: $fixture);
    $sourceBatch = $otherSource->prepare('wrong-source');
    [, $wrongSourceOrigin] = FX::materialize($sourceBatch, $otherSource->execution($sourceBatch));
    $otherTenant = FX::create();
    $tenantBatch = $otherTenant->prepare('wrong-tenant');
    [, $wrongTenantOrigin] = FX::materialize($tenantBatch, $otherTenant->execution($tenantBatch));

    $pdo = DB::connection()->getPdo();
    $before = DB::table('financial_transactions')->count();
    expect(DB::transactionLevel())->toBe(0);
    foreach (['missing', 'wrong-transaction', 'wrong-source', 'wrong-tenant', 'observed', 'conflict', 'wrong-execution'] as $scenario) {
        try {
            $pdo->beginTransaction();
            $origin = match ($scenario) {
                'wrong-transaction' => $existingOrigin,
                'wrong-source' => $wrongSourceOrigin,
                'wrong-tenant' => $wrongTenantOrigin,
                default => FX::reserveObservation(),
            };
            $transaction = DB::table('financial_transactions')->insertGetId(FX::transactionData($batch, $execution, $origin));
            if (in_array($scenario, ['observed', 'conflict', 'wrong-execution'], true)) {
                $data = $scenario === 'wrong-execution' ? FX::observationData($sameSource, $sameSourceExecution) : FX::observationData($batch, $execution, 1);
                DB::table('transaction_observations')->insert([
                    ...$data, 'id' => $origin, 'financial_transaction_id' => $transaction,
                    'outcome' => $scenario === 'wrong-execution' ? 'materialized' : $scenario,
                    'issue_codes' => $scenario === 'conflict' ? '{primary_amount_mismatch}' : '{}',
                ]);
            }

            expect(DB::table('financial_transactions')->where('id', $transaction)->exists())->toBeTrue();
            try {
                $pdo->commit();
                $this->fail("The $scenario origin committed.");
            } catch (PDOException $exception) {
                expect((string) $exception->getCode())->toBeIn(in_array($scenario, ['missing', 'wrong-source', 'wrong-tenant'], true)
                    ? ['23503', '23514'] : ['23514']);
            }
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        expect(DB::table('financial_transactions')->where('id', $transaction)->exists())->toBeFalse()
            ->and(DB::table('transaction_observations')->where('financial_transaction_id', $transaction)->exists())->toBeFalse();
    }

    expect(DB::table('financial_transactions')->count())->toBe($before)
        ->and(DB::table('transaction_observations')->where('id', $existingOrigin)->value('financial_transaction_id'))->toBe($existing);
});

it('enforces the trusted identity index across two PostgreSQL connections', function (): void {
    $fixture = FX::create(true);
    $first = $fixture->prepare('writer');
    $firstExecution = $fixture->execution($first);
    $second = $fixture->prepare('contender');
    $secondExecution = $fixture->execution($second, 2);

    config(['database.connections.phase32_competing' => config('database.connections.pgsql')]);
    $competitor = DB::connection('phase32_competing');
    $competitor->statement("SET lock_timeout = '150ms'");
    $pdo = DB::connection()->getPdo();

    try {
        $pdo->beginTransaction();
        $origin = FX::reserveObservation();
        $transaction = DB::table('financial_transactions')->insertGetId([
            ...FX::transactionData($first, $firstExecution, $origin), 'stable_external_id' => 'contended',
        ]);
        DB::table('transaction_observations')->insert([
            ...FX::observationData($first, $firstExecution),
            'id' => $origin, 'financial_transaction_id' => $transaction, 'outcome' => 'materialized', 'issue_codes' => '{}',
        ]);

        $race = [
            ...FX::transactionData($second, $secondExecution, FX::reserveObservation()), 'stable_external_id' => 'contended',
        ];
        foreach (['55P03', '23505'] as $state) {
            try {
                $competitor->table('financial_transactions')->insert($race);
                $this->fail("Expected competing insert to fail with $state.");
            } catch (PDOException $exception) {
                expect((string) $exception->getCode())->toBe($state);
            }
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
        }

        expect($competitor->table('financial_transactions')->where('stable_external_id', 'contended')->pluck('id')->all())->toBe([$transaction]);
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        DB::purge('phase32_competing');
    }
});
