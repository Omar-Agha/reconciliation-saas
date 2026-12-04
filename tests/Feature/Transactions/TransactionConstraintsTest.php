<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Transactions\PersistenceFixture as FX;

function phase32Rejects(callable $write, string $state = '23514'): void
{
    try {
        DB::transaction($write);
    } catch (PDOException $exception) {
        expect((string) $exception->getCode())->toBe($state);

        return;
    }

    test()->fail("Expected PostgreSQL to reject the write with SQLSTATE $state.");
}

it('pins a contract to one source and requires mode-specific provenance', function (): void {
    $fixture = FX::create();
    $source = $fixture->source;
    $tenant = $source->organization_id;
    $other = FX::create();
    $contract = [
        'organization_id' => $tenant, 'data_source_id' => $source->id, 'contract_version' => 1,
        'approved_by_user_id' => $fixture->actor->id, 'approved_at' => FX::TIME, 'identity_mode' => 'row_only',
    ];
    phase32Rejects(fn () => DB::table('transaction_source_contracts')->insert($contract), '23505');
    phase32Rejects(fn () => DB::table('transaction_source_contracts')->insert([...$contract, 'data_source_id' => $other->source->id]), '23503');
    foreach ([
        ['identity_mode' => 'stable_external'], ['identity_mode' => 'stable_external', 'identity_basis' => " \t"],
        ['identity_basis' => 'Unwanted identity'], ['identity_mode' => 'unknown'], ['contract_version' => 0],
    ] as $changes) {
        phase32Rejects(fn () => DB::table('transaction_source_contracts')->insert([...$contract, ...$changes]));
    }

    phase32Rejects(fn () => DB::table('transaction_source_contracts')->where('organization_id', $tenant)->update([
        'identity_mode' => 'stable_external', 'identity_basis' => 'Account',
    ]));
    phase32Rejects(fn () => DB::table('transaction_source_contracts')->where('organization_id', $tenant)->delete());
});

it('requires a Passed current Prepared validation in the exact published batch', function (): void {
    $fixture = FX::create(true);
    $parsed = $fixture->parsed('single');
    $old = $fixture->validate($parsed);
    $new = $fixture->validate($parsed);
    $ready = $parsed->refresh();
    phase32Rejects(fn () => $fixture->execution($ready));
    $prepared = $fixture->confirm($ready, $new);
    $data = $fixture->executionData($prepared);

    $sameTenant = FX::create(true, $fixture);
    $wrongSource = $sameTenant->prepare('wrong-source');
    $otherTenant = FX::create(true);
    $foreign = $otherTenant->prepare('foreign');
    $unassured = $fixture->prepare('unassured', stable: false);
    phase32Rejects(fn () => $fixture->execution($unassured));

    foreach ([
        ['import_validation_id' => $old->id],
        ['parsing_revision' => $prepared->published_revision + 1],
        ['expected_row_count' => 2],
        ['data_source_id' => $wrongSource->data_source_id],
        ['import_batch_id' => $foreign->id, 'import_validation_id' => $foreign->current_validation_id],
        ['mapping_attested_by_user_id' => null, 'mapping_attested_at' => null],
        ['mapping_attested_at' => null],
        ['status' => 'processing'],
        ['work_revision' => 2],
        ['observed_count' => 1, 'last_source_position' => 2],
    ] as $changes) {
        phase32Rejects(fn () => DB::table('normalization_executions')->insert([...$data, ...$changes]));
    }

    $fixture->execution($prepared);
    phase32Rejects(fn () => $fixture->execution($prepared, 2), '23505');
    $next = $fixture->prepare('sequence');
    phase32Rejects(fn () => $fixture->execution($next), '23505');
    expect($fixture->execution($next, 2))->toBeInt();
});

it('guards execution transitions, checkpoints, claim shape, pins and terminal records', function (): void {
    $fixture = FX::create();
    $batch = $fixture->prepare('execution', 2);
    $execution = $fixture->execution($batch, processing: false);
    $update = fn (array $fields) => DB::table('normalization_executions')->where('id', $execution)->update($fields);

    foreach ([
        ['status' => 'processing'],
        ['lease_token' => '1b778f32-d655-4f05-998a-374ca2a540ee'],
        ['available_at' => null],
        ['next_dispatch_at' => null],
        ['status' => 'completed'],
        ['last_source_position' => 2, 'observed_count' => 1],
        ['normalizer_version' => 2],
        ['catalog_version' => 2],
        ['import_batch_id' => $batch->id + 1],
        ['parsing_revision' => $batch->published_revision + 1],
        ['import_validation_id' => $batch->current_validation_id + 1],
        ['source_sequence' => 2],
        ['mapping_attested_at' => FX::TIME, 'mapping_attested_by_user_id' => $fixture->actor->id],
    ] as $changes) {
        phase32Rejects(fn () => $update($changes));
    }
    phase32Rejects(fn () => FX::materialize($batch, $execution));

    FX::claim($execution);
    foreach ([
        ['observed_count' => -1, 'last_source_position' => 2],
        ['observed_count' => 3, 'last_source_position' => 2],
        ['observed_count' => 2, 'last_source_position' => 1],
        ['observed_count' => 1, 'last_source_position' => 2, 'input_exhausted' => true],
        ['last_source_position' => 2],
        ['lease_until' => null],
        ['failed_at' => FX::TIME],
        ['published_at' => FX::TIME],
        ['work_revision' => 2],
    ] as $changes) {
        phase32Rejects(fn () => $update($changes));
    }
    FX::materialize($batch, $execution);
    $update(['materialized_count' => 1, 'last_source_position' => 2]);
    phase32Rejects(fn () => $update(['materialized_count' => 0, 'last_source_position' => 0]));
    phase32Rejects(fn () => $update(['last_source_position' => 3]));
    phase32Rejects(fn () => $update(['rejected_count' => 1]));
    phase32Rejects(fn () => FX::publish($execution, 3, materialized: 1));

    FX::fail($execution);
    phase32Rejects(fn () => FX::claim($execution));
    $ready = ['status' => 'pending', 'failed_at' => null, 'failure_code' => null, 'available_at' => FX::TIME, 'next_dispatch_at' => FX::TIME];
    phase32Rejects(fn () => $update($ready));
    phase32Rejects(fn () => $update([...$ready, 'work_revision' => 2, 'materialized_count' => 0, 'last_source_position' => 0]));
    $update([...$ready, 'work_revision' => 2]);
    FX::claim($execution);
    DB::table('transaction_observations')->insert(FX::observationData($batch, $execution, 1));
    phase32Rejects(fn () => $update([
        'status' => 'completed', 'last_source_position' => 3, 'input_exhausted' => true, 'rejected_count' => 1,
        'published_at' => FX::TIME, 'lease_token' => null, 'lease_until' => null, 'available_at' => null, 'next_dispatch_at' => null,
    ]));
    FX::publish($execution, 3, materialized: 1, rejected: 1);
    phase32Rejects(fn () => $update(['published_at' => '2026-12-05T00:00:00Z']));
    phase32Rejects(fn () => DB::table('normalization_executions')->where('id', $execution)->delete());
});

it('keeps evidence rows and canonical relationships scoped by batch, source and tenant', function (): void {
    $fixture = FX::create();
    $first = $fixture->prepare('first', 2);
    $second = $fixture->prepare('second');
    $sameTenant = FX::create(sameTenantAs: $fixture);
    $wrongSource = $sameTenant->prepare('wrong-source');
    $other = FX::create();
    $foreign = $other->prepare('foreign');

    $exec = $fixture->execution($first);
    $otherExec = $fixture->execution($second, 2);
    $wrongSourceExec = $sameTenant->execution($wrongSource);
    $foreignExec = $other->execution($foreign);
    [$localTx] = FX::materialize($first, $exec);
    [$sameTenantTx] = FX::materialize($wrongSource, $wrongSourceExec);
    [$foreignTx] = FX::materialize($foreign, $foreignExec);
    $row = FX::observationData($first, $exec, 1);

    foreach ([
        ['parsing_revision' => $first->published_revision + 1],
        ['import_batch_id' => $second->id],
        ['import_row_id' => FX::row($second)],
        ['import_row_id' => FX::row($wrongSource)],
        ['import_row_id' => FX::row($foreign)],
        ['normalization_execution_id' => $otherExec],
        ['financial_transaction_id' => $sameTenantTx, 'outcome' => 'observed', 'issue_codes' => '{}'],
        ['financial_transaction_id' => $foreignTx, 'outcome' => 'observed', 'issue_codes' => '{}'],
    ] as $changes) {
        phase32Rejects(fn () => DB::table('transaction_observations')->insert([...$row, ...$changes]), '23503');
    }
    phase32Rejects(fn () => DB::table('transaction_observations')->insert([...$row, 'normalization_execution_id' => $wrongSourceExec]));
    phase32Rejects(fn () => DB::table('transaction_observations')->insert([...$row, 'normalization_execution_id' => $foreignExec]));
    phase32Rejects(fn () => FX::materialize($first, $foreignExec, 1));

    DB::table('transaction_observations')->insert([
        ...$row, 'outcome' => 'observed', 'financial_transaction_id' => $localTx, 'issue_codes' => '{}',
    ]);
    phase32Rejects(fn () => DB::table('transaction_observations')->insert($row), '23505');
});

it('enforces byte-exact stable keys and keeps equal row-only financial facts distinct', function (): void {
    $fixture = FX::create(true);
    $batch = $fixture->prepare('ids', 12);
    $exec = $fixture->execution($batch);
    $keys = ['001', '1', 'Tx-1', 'tx-1', ' tx-1', 'tx-1 ', "\u{00E9}", "e\u{0301}", str_repeat("\u{00E9}", 127).'x'];
    foreach ($keys as $index => $key) {
        FX::materialize($batch, $exec, $index, ['stable_external_id' => $key]);
    }
    expect(DB::table('financial_transactions')->orderBy('id')->pluck('stable_external_id')->all())->toBe($keys);
    phase32Rejects(fn () => FX::materialize($batch, $exec, 9, ['stable_external_id' => '001']), '23505');

    foreach ([str_repeat("\u{00E9}", 128), '', '   ', "x\ty"] as $invalid) {
        phase32Rejects(fn () => FX::materialize($batch, $exec, 9, ['stable_external_id' => $invalid]));
    }
    $sameTenant = FX::create(true, $fixture);
    $sameTenantBatch = $sameTenant->prepare('same-tenant');
    FX::materialize($sameTenantBatch, $sameTenant->execution($sameTenantBatch), facts: ['stable_external_id' => '001']);
    $other = FX::create(true);
    $otherBatch = $other->prepare('other-tenant');
    FX::materialize($otherBatch, $other->execution($otherBatch), facts: ['stable_external_id' => '001']);

    $rowOnly = FX::create();
    $rowBatch = $rowOnly->prepare('row-only', 2);
    $rowExecution = $rowOnly->execution($rowBatch);
    phase32Rejects(fn () => FX::materialize($rowBatch, $rowExecution, facts: ['stable_external_id' => '001']));
    phase32Rejects(fn () => DB::table('transaction_observations')->insert([
        ...FX::observationData($rowBatch, $rowExecution), 'rejected_external_id' => '001',
    ]));
    [$first] = FX::materialize($rowBatch, $rowExecution);
    [$second] = FX::materialize($rowBatch, $rowExecution, 1);
    expect($first)->not->toBe($second)
        ->and(DB::table('financial_transactions')->where('stable_external_id', '001')->count())->toBe(3);
});

it('constrains primary fields, optional signed bounds, issue shapes and exact temporal fields', function (): void {
    $fixture = FX::create(true);
    $batch = $fixture->prepare('shapes', 3);
    $exec = $fixture->execution($batch);
    [$tx] = FX::materialize($batch, $exec);

    foreach ([
        ['amount_minor' => '-1'], ['amount_minor' => '1', 'direction' => null], ['direction' => 'unknown'],
        ['currency_code' => 'usd'], ['currency_scale' => 5], ['transaction_date' => 'infinity'],
        ['transaction_date' => '10000-01-01'], ['transaction_date' => '0001-01-01 BC'],
    ] as $facts) {
        phase32Rejects(fn () => FX::materialize($batch, $exec, 1, $facts));
    }
    phase32Rejects(fn () => FX::materialize($batch, $exec, 1, ['amount_minor' => '9223372036854775808']), '22003');

    $row = FX::observationData($batch, $exec, 1);
    foreach ([
        ['outcome' => 'unexpected'],
        ['outcome' => 'observed', 'issue_codes' => '{}'],
        ['outcome' => 'materialized', 'issue_codes' => '{}'],
        ['financial_transaction_id' => $tx],
        ['issue_codes' => '{}'], ['issue_codes' => '{NULL}'], ['issue_codes' => '{unknown}'],
        ['issue_codes' => '{excess_precision,excess_precision}'],
        ['issue_codes' => '{{excess_precision}}'],
        ['issue_codes' => '{primary_amount_mismatch}'],
        ['rejected_external_id' => str_repeat('x', 256)],
        ['observed_direction' => 'debit'], ['reference' => 'hidden'],
        ['fee_minor' => '1'], ['occurred_at' => FX::TIME, 'utc_offset_seconds' => 0],
        ['outcome' => 'conflict', 'financial_transaction_id' => $tx, 'issue_codes' => '{}'],
        ['outcome' => 'conflict', 'financial_transaction_id' => $tx, 'issue_codes' => '{excess_precision}'],
        ['outcome' => 'observed', 'financial_transaction_id' => $tx, 'issue_codes' => '{excess_precision}'],
    ] as $changes) {
        phase32Rejects(fn () => DB::table('transaction_observations')->insert([...$row, ...$changes]));
    }

    $accepted = [...$row, 'outcome' => 'observed', 'financial_transaction_id' => $tx, 'issue_codes' => '{}'];
    foreach ([
        ['rejected_external_id' => 'wrong'],
        ['gross_minor' => (string) PHP_INT_MIN], ['fee_minor' => (string) PHP_INT_MIN], ['net_minor' => (string) PHP_INT_MIN],
        ['occurred_at' => FX::TIME], ['utc_offset_seconds' => 0],
        ['occurred_at' => FX::TIME, 'utc_offset_seconds' => 86400],
        ['occurred_at' => FX::TIME, 'utc_offset_seconds' => -86400],
        ['occurred_at' => 'infinity', 'utc_offset_seconds' => 0],
        ['occurred_at' => '10000-01-01T00:00:00Z', 'utc_offset_seconds' => 0],
        ['occurred_at' => '2026-12-04T00:00:00.000001Z', 'utc_offset_seconds' => 0],
        ['reference' => str_repeat("\u{00E9}", 128)], ['description' => str_repeat('x', 8193)],
    ] as $changes) {
        phase32Rejects(fn () => DB::table('transaction_observations')->insert([...$accepted, ...$changes]));
    }
    DB::table('transaction_observations')->insert([...$row, 'rejected_external_id' => ' 001 ']);
    DB::table('transaction_observations')->insert([
        ...$accepted, 'import_row_id' => FX::row($batch, 2), 'occurred_at' => FX::TIME, 'utc_offset_seconds' => -86399,
    ]);
    expect(DB::table('transaction_observations')->count())->toBe(3);
});

it('blocks direct updates and deletions of canonical facts and linked evidence', function (): void {
    $fixture = FX::create(true);
    $batch = $fixture->prepare('immutable');
    $exec = $fixture->execution($batch);
    [$tx, $origin] = FX::materialize($batch, $exec, facts: ['stable_external_id' => 'retained']);
    FX::publish($exec, 2, materialized: 1);

    foreach ([
        ['amount_minor' => '200'], ['currency_code' => 'EUR'], ['currency_scale' => 4],
        ['stable_external_id' => 'changed'], ['transaction_date' => '2026-12-05'], ['data_source_id' => $batch->data_source_id + 1],
        ['organization_id' => $batch->organization_id + 1], ['created_from_observation_id' => $origin + 1],
        ['created_in_execution_id' => $exec + 1],
    ] as $changes) {
        phase32Rejects(fn () => DB::table('financial_transactions')->where('id', $tx)->update($changes));
    }
    phase32Rejects(fn () => DB::table('transaction_observations')->where('id', $origin)->update(['recorded_at' => '2026-12-05T00:00:00Z']));
    foreach ([
        'financial_transactions' => $tx, 'transaction_observations' => $origin, 'normalization_executions' => $exec,
        'import_rows' => FX::row($batch), 'import_batches' => $batch->id,
    ] as $table => $id) {
        phase32Rejects(fn () => DB::table($table)->where('id', $id)->delete());
    }
    phase32Rejects(fn () => DB::table('import_validations')->where('id', $batch->current_validation_id)->delete());
    phase32Rejects(fn () => DB::table('data_sources')->where('id', $batch->data_source_id)->delete(), '23001');
    phase32Rejects(fn () => DB::table('transaction_observations')->insert([...FX::observationData($batch, $exec), 'outcome' => 'rejected']));
    phase32Rejects(fn () => FX::materialize($batch, $exec));

    expect(DB::table('financial_transactions')->where('id', $tx)->value('amount_minor'))->toBe(100);
});
