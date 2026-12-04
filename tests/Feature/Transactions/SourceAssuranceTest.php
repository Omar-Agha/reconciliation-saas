<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Ingestion\Validation\FinancialRowValidator;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Actions\AttestNormalizationMapping;
use App\Modules\Transactions\Actions\RegisterTransactionSourceContract;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Normalization\NormalizationException;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Normalization\PreparedPin;
use App\Modules\Transactions\Normalization\SourceIdentityBasis;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Transactions\NormalizationFixture as NF;

function phase33Register(User $actor, int $organizationId, int $sourceId, TransactionIdentityMode $mode, ?SourceIdentityBasis $basis = null)
{
    return app(TenantContext::class)->runForMember($actor, $organizationId,
        fn () => app(RegisterTransactionSourceContract::class)->execute($actor, $sourceId, $mode, $basis));
}

function phase33Attest(User $actor, PreparedPin $pin, bool $assertion = true)
{
    return app(TenantContext::class)->runForMember($actor, $pin->organizationId,
        fn () => app(AttestNormalizationMapping::class)->execute($actor, $pin, $assertion));
}

it('authorizes owner and admin registration, records safe provenance and preserves immutable identity', function (): void {
    $owner = User::factory()->create();
    $organization = createTestOrganization($owner);
    $admin = User::factory()->create();
    addTestMember($organization, $admin, OrganizationRole::Admin);
    $stable = DataSource::factory()->for($organization)->create();
    $rowOnly = DataSource::factory()->for($organization)->create();
    $basis = new SourceIdentityBasis('Explicit provider account', 'Transfer event identifier', 'For the account lifetime');

    $first = phase33Register($owner, $organization->id, $stable->id, TransactionIdentityMode::StableExternal, $basis);
    $same = phase33Register($admin, $organization->id, $stable->id, TransactionIdentityMode::StableExternal, $basis);
    $second = phase33Register($admin, $organization->id, $rowOnly->id, TransactionIdentityMode::RowOnly);
    expect($same->id)->toBe($first->id)->and($same->approved_by_user_id)->toBe($owner->id)
        ->and($second->approved_by_user_id)->toBe($admin->id)
        ->and($first->identity_basis)->toBe($basis->encode())
        ->and(fn () => phase33Register($admin, $organization->id, $stable->id, TransactionIdentityMode::RowOnly))
        ->toThrow(DomainException::class, 'source_identity_contract_immutable')
        ->and(fn () => phase33Register($admin, $organization->id, $stable->id, TransactionIdentityMode::StableExternal,
            new SourceIdentityBasis('Changed account', 'Transfer ID', 'Lifetime')))->toThrow(DomainException::class, 'source_identity_contract_immutable')
        ->and(fn () => phase33Register($owner, $organization->id, $rowOnly->id, TransactionIdentityMode::StableExternal, $basis))
        ->toThrow(DomainException::class, 'source_identity_contract_immutable');
    $audits = AuditEvent::query()->where('action', AuditAction::TransactionSourceContractApproved->value)->orderBy('id')->get();
    expect($audits)->toHaveCount(2)
        ->and($audits[0]->actor_user_id)->toBe($owner->id)
        ->and($audits[0]->target_id)->toBe((string) $first->id)
        ->and($audits[0]->metadata)->toEqual(['data_source_id' => $stable->id, 'identity_mode' => 'stable_external', 'contract_version' => 1]);
});

it('rejects unauthorized, foreign, archived and malformed source registration', function (): void {
    $owner = User::factory()->create();
    $org = createTestOrganization($owner);
    $source = DataSource::factory()->for($org)->create();
    $otherOwner = User::factory()->create();
    $other = createTestOrganization($otherOwner);
    $foreignSource = DataSource::factory()->for($other)->create();

    foreach ([OrganizationRole::Analyst, OrganizationRole::Viewer] as $role) {
        $member = User::factory()->create();
        addTestMember($org, $member, $role);
        expect(fn () => phase33Register($member, $org->id, $source->id, TransactionIdentityMode::RowOnly))->toThrow(AuthorizationException::class);
    }
    $platform = User::factory()->create(['is_platform_admin' => true]);
    expect(fn () => phase33Register($platform, $org->id, $source->id, TransactionIdentityMode::RowOnly))->toThrow(AuthorizationException::class)
        ->and(fn () => phase33Register($owner, $org->id, $foreignSource->id, TransactionIdentityMode::RowOnly))->toThrow(ModelNotFoundException::class)
        ->and(fn () => phase33Register($owner, $org->id, $source->id, TransactionIdentityMode::StableExternal))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new SourceIdentityBasis('account', ' ', 'lifetime'))->toThrow(InvalidArgumentException::class);
    $source->archive($owner);
    $source->save();
    expect(fn () => phase33Register($owner, $org->id, $source->id, TransactionIdentityMode::RowOnly))->toThrow(DomainException::class, 'source_archived');
    $this->assertDatabaseCount('transaction_source_contracts', 0);
});

it('rolls back registration when its audit fails', function (): void {
    $owner = User::factory()->create();
    $org = createTestOrganization($owner);
    $source = DataSource::factory()->for($org)->create();
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION pg_temp.phase33_reject_audit() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            RAISE EXCEPTION 'synthetic audit failure' USING ERRCODE = '23514';
        END;
        $$;
        CREATE TRIGGER phase33_reject_audit BEFORE INSERT ON audit_events
            FOR EACH ROW WHEN (NEW.action = 'transaction_source_contract.approved')
            EXECUTE FUNCTION pg_temp.phase33_reject_audit();
        SQL);
    try {
        expect(fn () => phase33Register($owner, $org->id, $source->id, TransactionIdentityMode::RowOnly))
            ->toThrow(NormalizationStorageException::class, 'transaction_storage_failure');
        $this->assertDatabaseCount('transaction_source_contracts', 0);
        expect(AuditEvent::query()->where('action', AuditAction::TransactionSourceContractApproved->value)->count())->toBe(0);
    } finally {
        DB::statement('DROP TRIGGER phase33_reject_audit ON audit_events');
    }
});

it('serializes concurrent authorized registration on independent PostgreSQL connections', function (): void {
    $owner = User::factory()->create();
    $org = createTestOrganization($owner);
    $source = DataSource::factory()->for($org)->create();
    $other = new Process([
        PHP_BINARY, base_path('tests/Fixtures/Transactions/register-source-contract.php'), (string) $owner->id, (string) $org->id, (string) $source->id,
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test', 'DB_URL' => ''], timeout: 20);
    try {
        $id = DB::transaction(function () use ($owner, $org, $source, $other): int {
            DB::table('organizations')->where('id', $org->id)->lockForUpdate()->first();
            $other->start();
            $deadline = microtime(true) + 8;
            do {
                DB::statement('SELECT pg_stat_clear_snapshot()');
                $waiting = (bool) DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE application_name = 'phase33_contract_contender' AND wait_event_type = 'Lock')");
                if ($waiting) {
                    break;
                }
                usleep(25000);
            } while ($other->isRunning() && microtime(true) < $deadline);
            expect($waiting)->toBeTrue($other->getErrorOutput());

            return phase33Register($owner, $org->id, $source->id, TransactionIdentityMode::StableExternal,
                new SourceIdentityBasis('provider account', 'settlement event id', 'account lifetime'))->id;
        });

        expect($other->wait())->toBe(0, $other->getErrorOutput())
            ->and($other->getOutput())->toBe((string) $id)
            ->and(AuditEvent::query()->where('action', AuditAction::TransactionSourceContractApproved->value)->count())->toBe(1);
        $this->assertDatabaseCount('transaction_source_contracts', 1);
    } finally {
        $other->stop(0);
    }
});

it('attests only the exact historically prepared mapping under current owner and admin authority', function (): void {
    $fixture = NF::create();
    $source = $fixture->fixture->source;
    $owner = $fixture->fixture->actor;
    $organization = $source->organization()->firstOrFail();
    $original = $fixture->prepare("2026-12-04,1,USD,key\n");
    $source->forceFill(['default_currency' => 'JPY', 'timezone' => 'Asia/Tokyo'])->save();
    $pin = $fixture->rows($original)[0]->pin;

    $admin = User::factory()->create();
    $membership = addTestMember($organization, $admin, OrganizationRole::Admin);
    $assertion = phase33Attest($admin, $pin);
    expect($assertion->pin)->toBe($pin)
        ->and($assertion->actorId)->toBe($admin->id)
        ->and($assertion->externalIdentifierColumn)->toBe(4)
        ->and($assertion->mappingVersionId)->toBeNull()
        ->and($assertion->sourceContractVersion)->toBe(1)
        ->and(phase33Attest($owner, $pin)->actorId)->toBe($owner->id);
    $this->assertDatabaseCount('normalization_executions', 0);

    foreach ([
        new PreparedPin($pin->organizationId, $pin->sourceId, $pin->batchId, $pin->validationId + 1, $pin->parsingRevision, 1),
        new PreparedPin($pin->organizationId, $pin->sourceId, $pin->batchId, $pin->validationId, $pin->parsingRevision + 1, 1),
        new PreparedPin($pin->organizationId, $pin->sourceId, $pin->batchId, $pin->validationId, $pin->parsingRevision, 99),
    ] as $wrong) {
        expect(fn () => phase33Attest($owner, $wrong))->toThrow(NormalizationException::class);
    }

    $otherSource = NF::create(true, $fixture)->fixture->source;
    $wrongSource = new PreparedPin($pin->organizationId, $otherSource->id, $pin->batchId, $pin->validationId, $pin->parsingRevision, 1);
    expect(fn () => phase33Attest($owner, $wrongSource))->toThrow(ModelNotFoundException::class)
        ->and(fn () => phase33Attest($owner, $pin, false))->toThrow(NormalizationException::class);
    $analyst = User::factory()->create();
    addTestMember($organization, $analyst, OrganizationRole::Analyst);
    expect(fn () => phase33Attest($analyst, $pin))->toThrow(AuthorizationException::class);

    app(TenantContext::class)->runForMember($admin, $organization->id, function () use ($membership, $admin, $pin): void {
        $membership->delete();
        expect(fn () => app(AttestNormalizationMapping::class)->execute($admin, $pin, true))->toThrow(AuthorizationException::class);
    });
});

it('requires the declared identifier binding and an approved historical evaluator contract', function (): void {
    $fixture = NF::create();
    $owner = $fixture->fixture->actor;
    $withoutKey = $fixture->prepare("2026-12-04,1,USD\n", stable: false,
        bindings: ['transaction_date' => 1, 'amount' => 2, 'currency' => 3]);
    $unchecked = $fixture->prepare("2026-12-04,1,USD,unchecked\n", stable: false);
    foreach ([$withoutKey, $unchecked] as $batch) {
        expect(fn () => phase33Attest($owner, $fixture->rows($batch)[0]->pin))->toThrow(NormalizationException::class);
    }

    app()->instance(FinancialEvaluators::class, new FinancialEvaluators(2, [1 => FinancialRowValidator::class, 2 => FinancialRowValidator::class]));
    $notQualified = $fixture->prepare("2026-12-04,1,USD,unsupported\n");
    $pin = $fixture->rows($notQualified)[0]->pin;
    expect($pin->evaluatorVersion)->toBe(2)
        ->and(fn () => phase33Attest($owner, $pin))->toThrow(NormalizationException::class);
});
