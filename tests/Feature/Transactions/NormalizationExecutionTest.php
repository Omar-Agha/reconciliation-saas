<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Ingestion\Queries\PreparedNormalizationPage;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Actions\RetryNormalization;
use App\Modules\Transactions\Actions\StartNormalization;
use App\Modules\Transactions\Enums\EligibilityReason;
use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use App\Modules\Transactions\Normalization\CommitNormalization;
use App\Modules\Transactions\Normalization\NormalizationClaim;
use App\Modules\Transactions\Normalization\NormalizationClaimLost;
use App\Modules\Transactions\Normalization\NormalizationException;
use App\Modules\Transactions\Normalization\NormalizationLifecycle;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Queries\NormalizationStatusQuery;
use App\Modules\Transactions\Queries\PublishedTransactionEvidence;
use App\Modules\Transactions\Queries\PublishedTransactions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Ingestion\PublishedImport;
use Tests\Fixtures\Ingestion\Workbook;
use Tests\Fixtures\Transactions\ExecutionFixture as Execution;
use Tests\Fixtures\Transactions\NormalizationFixture;
use Tests\Fixtures\Transactions\PersistenceFixture;

beforeEach(fn () => Bus::fake([NormalizePreparedImport::class]));

it('rejects a checkpoint that skips a published row before it can commit provisional evidence', function (): void {
    $fixture = PersistenceFixture::create(false);
    $batch = $fixture->prepare('page-order', 3, false);
    $run = Execution::start($batch, $fixture->actor);

    app(TenantContext::class)->runForOrganization($batch->organization_id, function () use ($batch, $run): void {
        $claim = app(NormalizationLifecycle::class)->claim($batch->organization_id, $run->id, 1);
        $page = app(PreparedImportQuery::class)->normalizationPage($claim);
        $skipped = new PreparedNormalizationPage([$page->rows[1]], false, $page->expectedRowCount, $page->parserVersion, $page->evaluatorVersion);
        expect(fn () => app(CommitNormalization::class)->page($claim, $skipped, hrtime(true) + 10_000_000_000))
            ->toThrow(NormalizationException::class)
            ->and(DB::table('transaction_observations')->count())->toBe(0)
            ->and(DB::table('financial_transactions')->count())->toBe(0)
            ->and(Execution::execution($run->id)->last_source_position)->toBe(0);

        $checkpoint = app(CommitNormalization::class)->page($claim, $page, hrtime(true) + 10_000_000_000);
        app(CommitNormalization::class)->publish($checkpoint);
        expect(Execution::execution($run->id)->materialized_count)->toBe(3)
            ->and(Execution::auditCount('published', $run->id))->toBe(1);
    });
});

it('normalizes multi-page sparse CSV and XLSX through admission, job middleware and audited publication', function (): void {
    $fixture = PersistenceFixture::create(false);
    $lines = "date,amount,currency,external\n";
    for ($i = 1; $i <= 39; $i++) {
        $lines .= "2026-09-17,90071992547409.93,USD,\n\n";
    }
    $csv = PublishedImport::create($fixture->actor, $fixture->source, $lines);
    $csvValidation = $fixture->validate($csv, false);
    $csv = $fixture->confirm($csv, $csvValidation);
    $original = $csv->refresh()->getRawOriginal();
    $validation = $csvValidation->refresh()->getRawOriginal();
    $evidence = DB::table('import_rows')->where('import_batch_id', $csv->id)->orderBy('source_position')->get()->toArray();

    $rows = Workbook::HEADER;
    for ($i = 3; $i < 86; $i += 2) {
        $rows .= "<row r=\"$i\"><c r=\"A$i\" t=\"inlineStr\"><is><t>2026-09-18</t></is></c><c r=\"B$i\"><v>-12.34</v></c><c r=\"C$i\" t=\"inlineStr\"><is><t>USD</t></is></c></row>";
    }
    $workbook = Workbook::create($rows);
    $xlsx = PublishedImport::create($fixture->actor, $fixture->source,
        UploadedFile::fake()->createWithContent('ledger.xlsx', stream_get_contents($workbook)));
    fclose($workbook);
    $xlsx = $fixture->confirm($xlsx, $fixture->validate($xlsx, false));

    $first = Execution::start($csv, $fixture->actor);
    $second = Execution::start($xlsx, $fixture->actor);
    expect(Execution::start($csv, $fixture->actor)->id)->toBe($first->id)
        ->and([$first->sequence, $second->sequence])->toBe([1, 2]);
    Bus::assertDispatchedTimes(NormalizePreparedImport::class, 1);
    expect(DB::table('transaction_observations')->count())->toBe(0);
    Execution::deliver($csv->organization_id, $second->id);
    expect(Execution::execution($second->id)->status)->toBe(NormalizationStatus::Pending);
    Execution::deliver($csv->organization_id, $first->id);
    $this->artisan('transactions:normalize-pending')->assertSuccessful();
    Bus::assertDispatchedTimes(NormalizePreparedImport::class, 2);
    Execution::deliver($csv->organization_id, $second->id);
    Execution::deliver($csv->organization_id, $first->id);

    $csvResult = Execution::execution($first->id);
    $xlsxResult = Execution::execution($second->id);
    expect($csvResult->status)->toBe(NormalizationStatus::Completed)
        ->and($csvResult->outcomeCounts())->toBe(['materialized_count' => 39, 'observed_count' => 0, 'conflict_count' => 0, 'rejected_count' => 0])
        ->and($csvResult->last_source_position)->toBe(78)
        ->and($xlsxResult->status)->toBe(NormalizationStatus::Completed)
        ->and($xlsxResult->materialized_count)->toBe(42)
        ->and($xlsxResult->last_source_position)->toBe(85)
        ->and(DB::table('financial_transactions')->where('amount_minor', '9007199254740993')->where('transaction_date', '2026-09-17')->count())->toBe(39)
        ->and(DB::table('financial_transactions')->where('amount_minor', '1234')->where('direction', 'debit')->where('transaction_date', '2026-09-18')->count())->toBe(42)
        ->and($csv->refresh()->getRawOriginal())->toBe($original)
        ->and($csvValidation->refresh()->getRawOriginal())->toBe($validation)
        ->and(DB::table('import_rows')->where('import_batch_id', $csv->id)->orderBy('source_position')->get()->toArray())->toEqual($evidence);
    foreach ([$first, $second] as $request) {
        expect(Execution::auditCount('requested', $request->id))->toBe(1)
            ->and(Execution::auditCount('published', $request->id))->toBe(1);
    }
    expect(fn () => app(TenantContext::class)->organizationId())->toThrow(AuthorizationException::class);
});

it('publishes ordered stable overlap, rejection holds and optional enrichment together', function (): void {
    $fixture = NormalizationFixture::create();
    $owner = $fixture->fixture->actor;
    $head = $fixture->prepare("2026-09-17,10.00,USD,0001,base,,,,,,C\n2026-09-17,12.00,USD,0002,,,,,,,C\n2026-09-17,13.00,USD,0003,,,,,,,C\n");
    $later = $fixture->prepare("2026-09-17,10.00,USD,0001,alternate,,enriched,,,,C\n2026-09-17,99.00,USD,0002,,,,,,,C\n2026-09-17,13.001,USD,0003,,,,,,,C\n2026-09-17,14.00,USD,,,,,,,,C\n");
    $rejected = $fixture->prepare("2026-09-17,9.001,USD,Other,,,,,,,C\n");
    $first = Execution::start($head, $owner, true);
    $second = Execution::start($later, $owner, true);
    $third = Execution::start($rejected, $owner, true);
    $org = $head->organization_id;
    Execution::deliver($org, $third->id);
    Execution::deliver($org, $second->id);
    expect(DB::table('transaction_observations')->count())->toBe(0);
    Execution::deliver($org, $first->id);
    $tx = DB::table('financial_transactions')->where('stable_external_id', '0001')->first();
    $conflict = DB::table('financial_transactions')->where('stable_external_id', '0002')->first();
    $rejection = DB::table('financial_transactions')->where('stable_external_id', '0003')->first();
    $projections = app(PublishedTransactionEvidence::class);
    $before = $projections->find($org, $tx->id, true);
    expect($before->description)->toBeNull()->and($before->reference->value())->toBe('base');

    app(TenantContext::class)->runForOrganization($org, function () use ($org, $second, $tx, $conflict, $rejection, $before, $projections): void {
        $claim = app(NormalizationLifecycle::class)->claim($org, $second->id, 1);
        $page = app(PreparedImportQuery::class)->normalizationPage($claim);
        $claim = app(CommitNormalization::class)->page($claim, $page, hrtime(true) + 10_000_000_000);
        expect($projections->find($org, $tx->id, true))->toEqual($before)
            ->and($projections->find($org, $conflict->id)->ineligibility)->toBe([])
            ->and($projections->find($org, $rejection->id)->ineligibility)->toBe([])
            ->and(app(PublishedTransactions::class)->executionOutcomes($org, $second->id))->toHaveCount(0)
            ->and(app(PublishedTransactions::class)->page($org))->toHaveCount(3);
        app(CommitNormalization::class)->publish($claim);
    });

    Execution::deliver($org, $third->id);
    $after = $projections->find($org, $tx->id, true);
    expect($after->reference->isAmbiguous())->toBeTrue()
        ->and($after->description->value)->toBe('enriched')
        ->and($projections->find($org, $conflict->id)->ineligibility)->toContain(EligibilityReason::PublishedConflict)
        ->and($projections->find($org, $rejection->id)->ineligibility)->toContain(EligibilityReason::PublishedTrustedKeyRejection)
        ->and(Execution::execution($second->id)->outcomeCounts())->toBe(['materialized_count' => 1, 'observed_count' => 1, 'conflict_count' => 1, 'rejected_count' => 1])
        ->and(Execution::execution($third->id)->status)->toBe(NormalizationStatus::CompletedWithIssues)
        ->and(Execution::execution($third->id)->rejected_count)->toBe(1)
        ->and(DB::table('financial_transactions')->count())->toBe(4)
        ->and($tx->created_in_execution_id)->toBe($first->id);
});

it('fences the worker reader and enforces fresh membership for requested and retried work', function (): void {
    $fixture = PersistenceFixture::create(false);
    $owner = $fixture->actor;
    $batch = $fixture->prepare('authorization', 35, false);
    $org = $fixture->source->organization;
    $analyst = User::factory()->create();
    $viewer = User::factory()->create();
    $admin = User::factory()->create();
    $membership = addTestMember($org, $analyst, OrganizationRole::Analyst);
    addTestMember($org, $viewer, OrganizationRole::Viewer);
    addTestMember($org, $admin, OrganizationRole::Admin);
    expect(fn () => Execution::start($batch, $viewer))->toThrow(AuthorizationException::class)
        ->and(fn () => Execution::start($batch, $owner, validation: 999))->toThrow(NormalizationException::class);

    $request = Execution::start($batch, $analyst);
    expect(Execution::start($batch, $admin)->id)->toBe($request->id);
    $archivedBatch = $fixture->prepare('archive-new', 1, false);
    $fixture->source->archive($owner);
    $fixture->source->save();
    expect(fn () => Execution::start($archivedBatch, $owner))->toThrow(NormalizationException::class);

    $tenant = app(TenantContext::class);
    $lifecycle = app(NormalizationLifecycle::class);
    $reader = app(PreparedImportQuery::class);
    $tenant->runForMember($analyst, $org->id, function () use ($membership, $analyst, $batch, $request) {
        $membership->delete();
        expect(fn () => app(NormalizationStatusQuery::class)->find($analyst, $batch->data_source_id, $request->id))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => app(RetryNormalization::class)->execute($analyst, $batch->data_source_id, $request->id))
            ->toThrow(AuthorizationException::class);
    });

    $claim = $tenant->runForOrganization($org->id, function () use ($request, $org, $lifecycle, $reader): NormalizationClaim {
        expect($lifecycle->claim($org->id, $request->id, 2))->toBeNull();
        $claim = $lifecycle->claim($org->id, $request->id, 1);
        expect($lifecycle->claim($org->id, $request->id, 1))->toBeNull()
            ->and(fn () => $reader->normalizationPage($claim->at(1)))->toThrow(NormalizationClaimLost::class)
            ->and(fn () => $reader->normalizationPage(new NormalizationClaim($claim->pin, $claim->executionId, 2, $claim->token)))
            ->toThrow(NormalizationClaimLost::class)
            ->and(fn () => $reader->normalizationPage(new NormalizationClaim($claim->pin, $claim->executionId, 1, (string) Str::uuid())))
            ->toThrow(NormalizationClaimLost::class)
            ->and($reader->normalizationPage($claim)->rows)->toHaveCount(32);
        $lifecycle->fail($claim, NormalizationFailure::PreparedContract);

        return $claim;
    });
    $other = createTestOrganization(User::factory()->create());
    $tenant->runForOrganization($other->id, function () use ($reader, $claim): void {
        expect(fn () => $reader->normalizationPage($claim))->toThrow(NormalizationClaimLost::class);
    });
    Execution::deliver($other->id, $request->id);
    expect(Execution::execution($request->id)->status)->toBe(NormalizationStatus::Failed);

    $retried = $tenant->runForMember($admin, $org->id,
        fn () => app(RetryNormalization::class)->execute($admin, $batch->data_source_id, $request->id));
    expect($retried->workRevision)->toBe(2)
        ->and(Execution::execution($request->id)->requested_by_user_id)->toBe($analyst->id);
    Execution::deliver($org->id, $request->id, 1);
    expect(Execution::execution($request->id)->status)->toBe(NormalizationStatus::Pending);
    Execution::deliver($org->id, $request->id, 2);
    expect(Execution::execution($request->id)->status)->toBe(NormalizationStatus::Completed)
        ->and(Execution::auditCount('retried', $request->id))->toBe(1);
});

it('keeps state and audit atomic for request and publication failures', function (): void {
    $fixture = PersistenceFixture::create(false);
    $batch = $fixture->prepare('audit-fault', 34, false);
    DB::statement("ALTER TABLE audit_events ADD CONSTRAINT block_request CHECK (action <> 'normalization.requested')");
    expect(fn () => Execution::start($batch, $fixture->actor))->toThrow(NormalizationStorageException::class);
    expect(DB::table('normalization_executions')->count())->toBe(0);
    Bus::assertNotDispatched(NormalizePreparedImport::class);
    DB::statement('ALTER TABLE audit_events DROP CONSTRAINT block_request');
    $request = Execution::start($batch, $fixture->actor);

    DB::statement("ALTER TABLE audit_events ADD CONSTRAINT block_publish CHECK (action <> 'normalization.published')");
    Execution::deliver($batch->organization_id, $request->id);
    expect(Execution::execution($request->id)->status)->toBe(NormalizationStatus::Failed)
        ->and(Execution::execution($request->id)->materialized_count)->toBe(34)
        ->and(app(PublishedTransactions::class)->page($batch->organization_id))->toHaveCount(0)
        ->and(Execution::auditCount('published', $request->id))->toBe(0)
        ->and(Execution::auditCount('failed', $request->id))->toBe(1);
    DB::statement('ALTER TABLE audit_events DROP CONSTRAINT block_publish');
    app(TenantContext::class)->runForMember($fixture->actor, $batch->organization_id,
        fn () => app(RetryNormalization::class)->execute($fixture->actor, $batch->data_source_id, $request->id));
    Execution::deliver($batch->organization_id, $request->id, 2);
    expect(app(PublishedTransactions::class)->page($batch->organization_id))->toHaveCount(34)
        ->and(Execution::auditCount('published', $request->id))->toBe(1);
});

it('rejects unauthorized and incompatible admission without repinning an accepted stable execution', function (): void {
    $fixture = NormalizationFixture::create();
    $owner = $fixture->fixture->actor;
    $source = $fixture->fixture->source;
    $organization = $source->organization;
    $admin = User::factory()->create();
    $analyst = User::factory()->create();
    $platform = User::factory()->create(['is_platform_admin' => true]);
    $foreign = User::factory()->create();
    $foreignOrganization = createTestOrganization($foreign);
    $otherSource = DataSource::factory()->for($organization)->create();
    $withoutContract = new PersistenceFixture($owner, $otherSource);
    $ordinary = $withoutContract->prepare('no-contract', stable: false);
    $batch = $fixture->prepare('2026-09-17,10.00,USD,0001,,,,,,,C
');
    $incompatible = $fixture->prepare('2026-09-17,11.00,USD,0002,,,,,,,C
', stable: false);
    addTestMember($organization, $admin, OrganizationRole::Admin);
    addTestMember($organization, $analyst, OrganizationRole::Analyst);

    expect(fn () => Execution::start($batch, $analyst, true))->toThrow(AuthorizationException::class)
        ->and(fn () => Execution::start($batch, $platform, true))->toThrow(AuthorizationException::class)
        ->and(fn () => Execution::start($batch, $admin))->toThrow(NormalizationException::class)
        ->and(fn () => Execution::start($incompatible, $owner, true))->toThrow(NormalizationException::class)
        ->and(fn () => Execution::start($ordinary, $owner))->toThrow(NormalizationException::class)
        ->and(fn () => app(TenantContext::class)->runForMember($foreign, $foreignOrganization->id, fn () => app(StartNormalization::class)
            ->execute($foreign, $source->id, $batch->id, $batch->current_validation_id, true)))->toThrow(ModelNotFoundException::class);

    $request = Execution::start($batch, $admin, true);
    expect(Execution::execution($request->id)->mapping_attested_by_user_id)->toBe($admin->id)
        ->and(Execution::start($batch, $owner, true)->id)->toBe($request->id)
        ->and(fn () => app(TenantContext::class)->runForMember($owner, $organization->id, fn () => app(StartNormalization::class)
            ->execute($owner, $source->id, $batch->id, $batch->current_validation_id, true, normalizerVersion: 999)))
        ->toThrow(NormalizationException::class);
    $wrongSource = PersistenceFixture::create(false, $fixture->fixture)->source;
    expect(fn () => app(TenantContext::class)->runForMember($owner, $organization->id, fn () => app(StartNormalization::class)
        ->execute($owner, $wrongSource->id, $batch->id, $batch->current_validation_id)))->toThrow(ModelNotFoundException::class);

    app(TenantContext::class)->runForMember($admin, $organization->id, function () use ($admin, $organization, $request): void {
        Execution::deliver($organization->id, $request->id);
        expect(app(TenantContext::class)->membership()->user_id)->toBe($admin->id);
    });
    expect(Execution::execution($request->id)->status)->toBe(NormalizationStatus::Completed);
});

it('finishes accepted work after both requester revocation and source archival without a retry', function (): void {
    $fixture = PersistenceFixture::create(false);
    $batch = $fixture->prepare('pinned-authority', 2, false);
    $analyst = User::factory()->create();
    $membership = addTestMember($fixture->source->organization, $analyst, OrganizationRole::Analyst);
    $request = Execution::start($batch, $analyst);
    $membership->delete();
    $fixture->source->archive($fixture->actor);
    $fixture->source->save();

    expect(fn () => Execution::start($batch, $analyst))->toThrow(AuthorizationException::class);
    Execution::deliver($batch->organization_id, $request->id);
    expect(Execution::execution($request->id)->status)->toBe(NormalizationStatus::Completed)
        ->and(Execution::execution($request->id)->materialized_count)->toBe(2)
        ->and(Execution::auditCount('retried', $request->id))->toBe(0);
});
