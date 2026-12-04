<?php

declare(strict_types=1);

use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Enums\ObservationOutcome;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Models\NormalizationExecution;
use App\Modules\Transactions\Models\TransactionSourceContract;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\MoneyError;
use App\Modules\Transactions\Money\MoneyException;
use App\Modules\Transactions\Queries\PublishedTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Transactions\PersistenceFixture as FX;

it('hydrates exact canonical amounts and optional signed components with pinned catalog scale', function (): void {
    $fixture = FX::create(true);
    $batch = $fixture->prepare('money', 6);
    $execution = $fixture->execution($batch);
    $catalog = new CurrencyCatalog;
    $query = new PublishedTransactions;

    $cases = [
        ['USD', 2, '9223372036854775807', 'debit'],
        ['JPY', 0, '9007199254740993', 'credit'],
        ['KWD', 3, '150125', 'credit'],
        ['USD', 2, '0', null],
        ['USD', 2, '0', 'debit'],
        ['USD', 2, '0', 'credit'],
    ];
    $ids = [];
    foreach ($cases as $ordinal => [$code, $scale, $units, $direction]) {
        [$ids[]] = FX::materialize($batch, $execution, $ordinal, [
            'currency_code' => $code, 'currency_scale' => $scale, 'amount_minor' => $units,
            'direction' => $direction, 'stable_external_id' => "private-$ordinal",
        ], $ordinal === 0 ? [
            'gross_minor' => '-9223372036854775807', 'fee_minor' => '9007199254740993', 'net_minor' => '-7',
            'observed_direction' => 'debit', 'reference' => ' private ', 'description' => 'private description',
            'occurred_at' => '2026-12-03T20:00:00Z', 'utc_offset_seconds' => 19800,
        ] : []);
    }

    expect($query->page($batch->organization_id))->toHaveCount(0);
    FX::publish($execution, 7, materialized: 6);
    foreach ($cases as $ordinal => [$code, $scale, $units, $direction]) {
        $transaction = $query->find($batch->organization_id, $ids[$ordinal]);
        expect($transaction->primaryAmount($catalog)->jsonSerialize())
            ->toBe(['minor_units' => $units, 'currency' => $code, 'scale' => $scale])
            ->and($transaction->direction?->value)->toBe($direction)
            ->and(json_decode($transaction->toJson(), true)['amount_minor'])->toBe($units)
            ->and($transaction->toArray())->not->toHaveKeys(['stable_external_id', 'created_from_observation_id', 'creation_catalog_version']);
    }

    $first = $query->find($batch->organization_id, $ids[0]);
    $origin = $query->lineage($batch->organization_id, $first->id)->sole();
    $components = $origin->monetaryComponents($first, $catalog);
    expect(array_map(fn ($amount) => $amount->minorUnits(), $components))->toBe([
        'gross' => -PHP_INT_MAX, 'fee' => 9007199254740993, 'net' => -7,
    ])->and($origin->observed_direction)->toBe(TransactionDirection::Debit)
        ->and($origin->civilDate($first))->toBe('2026-12-04')
        ->and($origin->occurred_at->utc()->format('Y-m-d\TH:i:s\Z'))->toBe('2026-12-03T20:00:00Z')
        ->and($origin->utc_offset_seconds)->toBe(19800)
        ->and($origin->toArray())->not->toHaveKeys(['reference', 'description', 'import_row_id', 'gross_minor']);

    $dateOnly = $query->lineage($batch->organization_id, $ids[1])->sole();
    expect($dateOnly->occurred_at)->toBeNull()->and($dateOnly->utc_offset_seconds)->toBeNull()
        ->and($dateOnly->civilDate($query->find($batch->organization_id, $ids[1])))->toBe('2026-12-04')
        ->and(fn () => $dateOnly->monetaryComponents($first, $catalog))->toThrow(InvalidArgumentException::class);

    expect($query->page($batch->organization_id, $fixture->source->id, ['date' => '2026-12-04', 'id' => $ids[1]], 2)->modelKeys())
        ->toBe([$ids[2], $ids[3]]);
});

it('publishes only visible records and outcomes across execution boundaries', function (): void {
    $fixture = FX::create(true);
    $batch = $fixture->prepare('original');
    $execution = $fixture->execution($batch);
    [$transaction, $origin] = FX::materialize($batch, $execution, facts: ['stable_external_id' => 'secret']);
    FX::publish($execution, 2, materialized: 1);

    $following = $fixture->prepare('following', 3);
    $next = $fixture->execution($following, 2);
    DB::table('transaction_observations')->insert([
        ...FX::observationData($following, $next),
        'outcome' => 'observed', 'financial_transaction_id' => $transaction, 'issue_codes' => '{}', 'reference' => 'later',
    ]);
    DB::table('transaction_observations')->insert([
        ...FX::observationData($following, $next, 1),
        'outcome' => 'conflict', 'financial_transaction_id' => $transaction, 'issue_codes' => '{primary_amount_mismatch}',
    ]);
    DB::table('transaction_observations')->insert([
        ...FX::observationData($following, $next, 2), 'rejected_external_id' => 'unresolved',
    ]);

    $failed = $fixture->prepare('failed');
    $failedExecution = $fixture->execution($failed, 3);
    [$provisional] = FX::materialize($failed, $failedExecution, facts: ['stable_external_id' => 'reserved']);
    FX::fail($failedExecution);

    $tenant = $batch->organization_id;
    $query = new PublishedTransactions;
    expect($query->lineage($tenant, $transaction)->modelKeys())->toBe([$origin])
        ->and($query->find($tenant, $provisional))->toBeNull()
        ->and($query->executionOutcomes($tenant, $failedExecution))->toHaveCount(0)
        ->and($query->executionOutcomes($tenant, $next))->toHaveCount(0)
        ->and($query->page($tenant + 1000))->toHaveCount(0)
        ->and($query->lineage($tenant + 1000, $transaction))->toHaveCount(0)
        ->and($query->executionOutcomes($tenant + 1000, $execution))->toHaveCount(0);

    FX::publish($next, 4, observed: 1, conflict: 1, rejected: 1);
    $outcomes = $query->executionOutcomes($tenant, $next);
    expect($outcomes->pluck('outcome')->all())->toBe([ObservationOutcome::Observed, ObservationOutcome::Conflict, ObservationOutcome::Rejected])
        ->and($outcomes[1]->issue_codes_json)->toBe(['primary_amount_mismatch'])
        ->and($outcomes[2]->financial_transaction_id)->toBeNull()
        ->and($outcomes[2]->toArray())->not->toHaveKey('rejected_external_id')
        ->and(fn () => $outcomes[1]->civilDate($query->find($tenant, $transaction)))->toThrow(InvalidArgumentException::class)
        ->and($query->lineage($tenant, $transaction))->toHaveCount(3)
        ->and($query->page($tenant)->modelKeys())->toBe([$transaction]);

    $failedState = NormalizationExecution::query()->where('organization_id', $tenant)->findOrFail($failedExecution);
    expect($failedState->status)->toBe(NormalizationStatus::Failed)
        ->and($failedState->failure_code)->toBe(NormalizationFailure::RetryExhausted)
        ->and($failedState->toArray())->not->toHaveKeys(['lease_token', 'requested_by_user_id', 'import_validation_id'])
        ->and(TransactionSourceContract::query()->where('organization_id', $tenant)->sole()->identity_mode)->toBe(TransactionIdentityMode::StableExternal);
});

it('keeps an observation hidden when its canonical origin is unpublished and exposes all-rejected publications', function (): void {
    $fixture = FX::create();
    $batch = $fixture->prepare('hidden');
    $execution = $fixture->execution($batch);
    [$transaction] = FX::materialize($batch, $execution);

    $later = $fixture->prepare('dependent');
    $next = $fixture->execution($later, 2);
    DB::table('transaction_observations')->insert([
        ...FX::observationData($later, $next),
        'outcome' => 'observed', 'financial_transaction_id' => $transaction, 'issue_codes' => '{}',
    ]);
    FX::publish($next, 2, observed: 1);

    $rejected = $fixture->prepare('all-rejected');
    $rejectedExecution = $fixture->execution($rejected, 3);
    DB::table('transaction_observations')->insert(FX::observationData($rejected, $rejectedExecution));
    FX::publish($rejectedExecution, 2, rejected: 1);

    $query = new PublishedTransactions;
    expect($query->lineage($batch->organization_id, $transaction))->toHaveCount(0)
        ->and($query->executionOutcomes($batch->organization_id, $next))->toHaveCount(0)
        ->and($query->executionOutcomes($batch->organization_id, $rejectedExecution)->sole()->outcome)->toBe(ObservationOutcome::Rejected)
        ->and($query->page($batch->organization_id))->toHaveCount(0);

    FX::publish($execution, 2, materialized: 1);
    expect($query->lineage($batch->organization_id, $transaction))->toHaveCount(2);
});

it('rejects a persisted scale that disagrees with the pinned catalog during hydration', function (): void {
    $fixture = FX::create();
    $batch = $fixture->prepare('catalog');
    $execution = $fixture->execution($batch);
    [$transaction] = FX::materialize($batch, $execution, facts: ['currency_scale' => 3]);
    FX::publish($execution, 2, materialized: 1);

    $record = (new PublishedTransactions)->find($batch->organization_id, $transaction);
    expect(fn () => $record->primaryAmount(new CurrencyCatalog))->toThrow(MoneyException::class, MoneyError::ScaleMismatch->value);
});
