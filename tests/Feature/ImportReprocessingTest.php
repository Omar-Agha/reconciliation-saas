<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\ConfirmImport;
use App\Modules\Ingestion\Actions\ManageImportBatchLifecycle;
use App\Modules\Ingestion\Actions\ManageImportReprocessing;
use App\Modules\Ingestion\Actions\ManageMappingTemplates;
use App\Modules\Ingestion\Actions\RunImportValidation;
use App\Modules\Ingestion\Actions\StartImportParsing;
use App\Modules\Ingestion\Actions\StartImportValidation;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Ingestion\Enums\ReprocessingReason;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Jobs\ValidateImportBatch;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportParsePublication;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Models\MappingVersion;
use App\Modules\Ingestion\Queries\ImportPreviewQuery;
use App\Modules\Ingestion\Queries\ImportReprocessingQuery;
use App\Modules\Ingestion\Queries\ImportValidationQuery;
use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Actions\RegisterTransactionSourceContract;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Ingestion\ReprocessingFixture as Fixture;
use Tests\Fixtures\Transactions\ExecutionFixture as Execution;
use Tests\Fixtures\Transactions\PersistenceFixture;

beforeEach(function (): void {
    Storage::fake('ingestion');
    config(['ingestion.reprocessing.enabled' => true]);
});

function reprocessingAuditCount(AuditAction $action, ImportBatch $batch): int
{
    return AuditEvent::query()->where('organization_id', $batch->organization_id)
        ->where('target_id', (string) $batch->id)->where('action', $action->value)->count();
}

function reprocessingPublications(ImportBatch $batch): int
{
    return ImportParsePublication::query()->where('organization_id', $batch->organization_id)
        ->where('data_source_id', $batch->data_source_id)->where('import_batch_id', $batch->id)->count();
}

it('reprocesses the formatted workbook in place and normalizes only the four freshly prepared rows', function (): void {
    Bus::fake([NormalizePreparedImport::class]);
    $fixture = Fixture::create();
    $batch = $fixture->batch;
    $actor = $fixture->actor;
    $finance = new PersistenceFixture($actor, $fixture->source);
    $oldPublication = $batch->currentPublication();
    $invalid = $finance->validate($batch, false);
    $batch->refresh();

    $oldRows = $oldPublication->rows()->orderBy('source_position')->get()->map->getRawOriginal()->all();
    $oldValidation = $invalid->getRawOriginal();
    expect($oldPublication->parser_version)->toBe(1)
        ->and(array_column($oldRows, 'source_position'))->toBe([2, 3, 4, 5, 6])
        ->and($invalid->status)->toBe(ValidationStatus::Invalid);

    // Keep multi-publication fixtures out of teardown through pre-history schema migrations.
    DB::beginTransaction();
    try {
        $requestId = (string) Str::uuid();
        $work = $fixture->admit($requestId);
        $status = $fixture->asMember(fn () => app(ImportReprocessingQuery::class)->find($actor, $batch->data_source_id, $batch->id));
        expect($work->current_validation_id)->toBeNull()->and($status)->toMatchArray([
            'status' => 'parsing', 'base_revision' => $oldPublication->parsing_revision, 'target_version' => 2,
        ]);
        expect($fixture->admit($requestId)->processing_revision)->toBe($work->processing_revision)
            ->and(reprocessingAuditCount(AuditAction::ImportReprocessingStarted, $batch))->toBe(1);
        expect(fn () => $fixture->asMember(fn () => app(ConfirmImport::class)->execute($actor, $batch->id, $invalid->id)))
            ->toThrow(ValidationException::class);
        expect(fn () => $fixture->asMember(fn () => app(StartImportValidation::class)->execute($actor, $batch->id, $invalid->request_key, inlineMapping: $invalid->inline_mapping)))
            ->toThrow(ValidationException::class);

        Fixture::deliver($work);
        DB::statement('SET CONSTRAINTS import_parse_publications_attached, import_batches_reprocess_commit IMMEDIATE');
        Fixture::deliver($work);
        $batch->refresh();
        $new = $batch->currentPublication();
        expect($batch->status)->toBe(ImportBatchStatus::AwaitingMapping)
            ->and($batch->file_sha256)->toBe(hash('sha256', $fixture->bytes))
            ->and(Storage::disk('ingestion')->get($batch->object_key))->toBe($fixture->bytes)
            ->and($new->parser_config)->toBe($oldPublication->parser_config)
            ->and($new->parser_version)->toBe(2)
            ->and($new->record_count)->toBe(4)
            ->and($new->parser_metadata['blank_position_sample'])->toBe([6])
            ->and($batch->current_validation_id)->toBeNull()
            ->and($batch->reprocess_request_id)->toBeNull()
            ->and($invalid->refresh()->getRawOriginal())->toBe($oldValidation)
            ->and($invalid->publication()->rows()->orderBy('source_position')->get()->map->getRawOriginal()->all())->toBe($oldRows)
            ->and(reprocessingPublications($batch))->toBe(2)
            ->and(reprocessingAuditCount(AuditAction::ImportReprocessingCompleted, $batch))->toBe(1);
        $oldLast = $fixture->asMember(fn () => app(ImportPreviewQuery::class)->source($actor, $batch->id, $invalid->id, 6)->items()[0]);
        $newPositions = $fixture->asMember(fn () => app(ImportPreviewQuery::class)->source($actor, $batch->id)->getCollection()->pluck('source_position')->all());
        $errors = $fixture->asMember(fn () => app(ImportValidationQuery::class)->diagnostics($actor, $batch->id, $invalid->id, position: 6)->items()[0]);
        expect($oldLast->id)->toBe($oldRows[4]['id'])
            ->and($newPositions)->toBe([2, 3, 4, 5])
            ->and(array_column($errors['issues'], 'field'))->toEqualCanonicalizing(['transaction_date', 'amount', 'currency']);
        expect(fn () => DB::transaction(fn () => DB::table('import_rows')->where('id', $oldLast->id)->delete()))->toThrow(QueryException::class, 'Published source rows are immutable');
        expect(fn () => $fixture->asMember(fn () => app(StartImportValidation::class)->execute($actor, $batch->id, $invalid->request_key, inlineMapping: $invalid->inline_mapping)))
            ->toThrow(ValidationException::class);

        $duplicate = app(UploadImportBatch::class)->execute($actor, $batch->organization_id, $batch->data_source_id,
            UploadedFile::fake()->createWithContent('same-bytes.xlsx', $fixture->bytes));
        expect($duplicate->created)->toBeFalse()->and($duplicate->batch->id)->toBe($batch->id);
        $fresh = $fixture->asMember(fn () => app(StartImportValidation::class)->execute(
            $actor, $batch->id, (string) Str::uuid(), inlineMapping: $invalid->inline_mapping,
        ));
        $validator = new ValidateImportBatch($batch->organization_id, $batch->id, $fresh->revision);
        $validator->middleware()[0]->handle($validator, fn () => $validator->handle(app(RunImportValidation::class)));
        $fresh->refresh();
        $prepared = $finance->confirm($batch, $fresh);
        $replay = $fixture->asMember(fn () => app(PreparedImportQuery::class)->page($actor, $batch->id));
        expect($fresh->status)->toBe(ValidationStatus::Passed)
            ->and($replay['evidence']['parsing_revision'])->toBe($new->parsing_revision)
            ->and($replay['evidence']['validation_id'])->toBe($fresh->id)
            ->and($replay['evidence']['row_count'])->toBe(4);
        $fixture->asMember(fn () => app(RegisterTransactionSourceContract::class)->execute($actor, $batch->data_source_id, TransactionIdentityMode::RowOnly));
        $run = Execution::start($prepared, $actor);
        Execution::deliver($batch->organization_id, $run->id);
        expect(Execution::execution($run->id)->status)->toBe(NormalizationStatus::Completed)
            ->and(Execution::execution($run->id)->materialized_count)->toBe(4);
    } finally {
        DB::rollBack();
    }
});

it('authorizes exact scoped admission and lets admitted work finish despite archive and revocation', function (): void {
    $fixture = Fixture::create();
    $batch = $fixture->batch;
    $id = (string) Str::uuid();
    $actor = $fixture->actor;
    $action = app(ManageImportReprocessing::class);
    $otherSource = DataSource::factory()->for($fixture->source->organization)->create();
    $admin = User::factory()->create();
    $analyst = User::factory()->create();
    $unverified = User::factory()->unverified()->create();
    addTestMember($fixture->source->organization, $admin, OrganizationRole::Admin);
    addTestMember($fixture->source->organization, $analyst, OrganizationRole::Analyst);
    addTestMember($fixture->source->organization, $unverified, OrganizationRole::Admin);
    expect(fn () => $fixture->admit($id, $analyst))->toThrow(AuthorizationException::class)
        ->and(fn () => $fixture->admit($id, $unverified))->toThrow(AuthorizationException::class)
        ->and(fn () => $fixture->asMember(fn () => $action->start($actor, $otherSource->id, $batch->id, 2, 2, $id, ReprocessingReason::EmptyRowPolicy, true)))
        ->toThrow(ModelNotFoundException::class)
        ->and(fn () => $fixture->asMember(fn () => $action->start($actor, $batch->data_source_id, $batch->id, 2, 2, $id, ReprocessingReason::EmptyRowPolicy, false)))
        ->toThrow(ValidationException::class)
        ->and(fn () => $fixture->asMember(fn () => $action->start($actor, $batch->data_source_id, $batch->id, 2, 1, $id, ReprocessingReason::EmptyRowPolicy, true)))
        ->toThrow(ValidationException::class);

    $foreign = createTestOrganization($actor, 'Foreign');
    expect(fn () => app(TenantContext::class)->runForMember($actor, $foreign->id,
        fn () => $action->start($actor, $batch->data_source_id, $batch->id, 2, 2, $id, ReprocessingReason::EmptyRowPolicy, true)))
        ->toThrow(ModelNotFoundException::class);

    $manage = app(ManageDataSources::class);
    $fixture->asMember(fn () => $manage->archive($actor, $batch->data_source_id));
    expect(fn () => $fixture->admit($id))->toThrow(ValidationException::class);
    $fixture->asMember(fn () => $manage->restore($actor, $batch->data_source_id));
    $work = $fixture->admit($id, $admin);
    $fixture->asMember(fn () => $manage->archive($actor, $batch->data_source_id));
    $fixture->source->organization->memberships()->where('user_id', $admin->id)->delete();
    expect(fn () => $fixture->asMember(fn () => $action->cancel($admin, $batch->data_source_id, $batch->id, $id, $work->processing_revision, true), $admin))
        ->toThrow(AuthorizationException::class);
    Fixture::deliver($work);
    expect($batch->refresh()->parser_version)->toBe(2)->and(reprocessingPublications($batch))->toBe(2);
});

it('rolls back replacement publication if the audit fails and retries the same revision', function (): void {
    $fixture = Fixture::create();
    $work = $fixture->admit((string) Str::uuid());
    DB::statement("ALTER TABLE audit_events ADD CONSTRAINT fixture_reprocessing_audit CHECK (action <> 'import_batch.reprocessing_completed')");
    try {
        Fixture::deliver($work);
        expect($work->refresh()->status)->toBe(ImportBatchStatus::Parsing)
            ->and($work->published_revision)->toBe($work->reprocess_base_revision)
            ->and(reprocessingPublications($work))->toBe(1)
            ->and(reprocessingAuditCount(AuditAction::ImportReprocessingCompleted, $work))->toBe(0);
    } finally {
        DB::statement('ALTER TABLE audit_events DROP CONSTRAINT fixture_reprocessing_audit');
    }
    Fixture::deliver($work);
    expect($work->refresh()->parser_version)->toBe(2)
        ->and(reprocessingPublications($work))->toBe(2)
        ->and(reprocessingAuditCount(AuditAction::ImportReprocessingCompleted, $work))->toBe(1);
});

it('checks the lease at commit and recovers without making uncommitted evidence visible', function (): void {
    $fixture = Fixture::create();
    $work = $fixture->admit((string) Str::uuid());
    $deadline = null;
    DB::listen(function (QueryExecuted $query) use ($work, &$deadline): void {
        if ($deadline === null && str_starts_with($query->sql, 'insert into "import_rows"')) {
            DB::table('import_batches')->where('id', $work->id)->update(['parse_lease_until' => DB::raw("clock_timestamp() + interval '3 seconds'")]);
            $deadline = DB::scalar('SELECT parse_lease_until::text FROM import_batches WHERE id = ?', [$work->id]);
        }
    });
    $bump = true;
    AuditEvent::creating(function (AuditEvent $event) use (&$bump, &$deadline): void {
        if ($bump && $event->action === AuditAction::ImportReprocessingCompleted) {
            $bump = false;
            DB::select('SELECT pg_sleep(greatest(0, extract(epoch FROM (?::timestamptz - clock_timestamp()))) + 0.25)', [$deadline]);
        }
    });
    Fixture::deliver($work);
    expect($deadline)->not->toBeNull()->and($bump)->toBeFalse()
        ->and($work->refresh()->status)->toBe(ImportBatchStatus::Parsing)
        ->and(reprocessingPublications($work))->toBe(1)
        ->and(reprocessingAuditCount(AuditAction::ImportReprocessingCompleted, $work))->toBe(0);
    Fixture::deliver($work);
    expect($work->refresh()->parser_version)->toBe(2)->and(reprocessingPublications($work))->toBe(2);
});

it('retains the request when cancelled after staging, then resumes mapping or explicitly retries', function (bool $retry): void {
    $fixture = Fixture::create();
    $id = (string) Str::uuid();
    $work = $fixture->admit($id);
    $disk = Storage::disk('ingestion');
    $disk->makeDirectory('reprocess-fixture');
    $barrier = $disk->path('reprocess-fixture');
    $worker = new Process([
        PHP_BINARY, base_path('tests/Fixtures/parse-import-batch.php'), (string) $work->organization_id,
        (string) $work->id, (string) $work->processing_revision, $disk->path(''), $barrier,
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test', 'DB_URL' => ''], timeout: 20);
    $worker->start();
    try {
        $deadline = microtime(true) + 10;
        while (! file_exists($barrier.'/ready') && $worker->isRunning() && microtime(true) < $deadline) {
            usleep(25000);
            clearstatcache();
        }
        expect(file_exists($barrier.'/ready'))->toBeTrue($worker->getErrorOutput())
            ->and(ImportRow::query()->staged($work)->count())->toBe(1)
            ->and($work->currentPublication()->record_count)->toBe(5);
        $service = app(ManageImportReprocessing::class);
        $actor = $fixture->actor;
        expect(fn () => $fixture->asMember(fn () => app(ManageImportBatchLifecycle::class)->cancel($actor, $work->id)))
            ->toThrow(ValidationException::class);
        $cancelled = $fixture->asMember(fn () => $service->cancel($actor, $work->data_source_id, $work->id, $id, $work->processing_revision, true));
        touch($barrier.'/release');
        $worker->wait();
        expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput())
            ->and($cancelled->status)->toBe(ImportBatchStatus::Cancelled)
            ->and($cancelled->reprocess_request_id)->toBe($id)
            ->and(ImportRow::query()->staged($work)->count())->toBe(0)
            ->and(reprocessingPublications($work))->toBe(1);
        $resumed = $fixture->asMember(fn () => $retry
            ? $service->retry($actor, $work->data_source_id, $work->id, $id, $cancelled->processing_revision, true)
            : $service->resumeMapping($actor, $work->data_source_id, $work->id, $id, $cancelled->processing_revision, true));
        expect($resumed->processing_revision)->toBeGreaterThan($cancelled->processing_revision)
            ->and($resumed->current_validation_id)->toBeNull();
        if ($retry) {
            expect($resumed->reprocess_request_id)->toBe($id)->and($resumed->reprocess_parser_config)->toBe($work->reprocess_parser_config);
            Fixture::deliver($resumed);
        }
        expect($resumed->refresh()->status)->toBe(ImportBatchStatus::AwaitingMapping)
            ->and($resumed->parser_version)->toBe($retry ? 2 : 1)
            ->and($resumed->reprocess_request_id)->toBeNull();
    } finally {
        $worker->stop(0, 9);
        $disk->deleteDirectory('reprocess-fixture');
    }
})->with([true, false]);

it('reports an unavailable pinned version without treating it as a workbook feature', function (): void {
    $fixture = Fixture::create(false);
    $actor = $fixture->actor;
    $batch = app(UploadImportBatch::class)->execute($actor, $fixture->source->organization_id, $fixture->source->id,
        UploadedFile::fake()->createWithContent('future.csv', "date,amount\n2026-12-05,5\n"))->batch;
    $batch = $fixture->asMember(fn () => app(StartImportParsing::class)
        ->execute($actor, $batch->id, ['header' => 1, 'delimiter' => ',']));
    DB::table('import_batches')->where('id', $batch->id)->update(['parser_version' => 19]);
    Fixture::deliver($batch);
    expect($batch->refresh()->failure_code)->toBe(ParsingFailure::VersionUnavailable)
        ->and($batch->published_revision)->toBeNull()
        ->and($batch->parser_version)->toBe(19);
});

it('allows a failed validation limit to enter reprocessing while retaining the exact retry intent on worker failure', function (): void {
    $fixture = Fixture::create();
    $batch = $fixture->batch;
    $finance = new PersistenceFixture($fixture->actor, $fixture->source);
    config(['ingestion.validation.max_rows' => 1]);
    $invalid = $finance->validate($batch, false);
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Failed)->and($invalid->status)->toBe(ValidationStatus::Failed);

    $id = (string) Str::uuid();
    $work = $fixture->admit($id);
    config(['ingestion.parsing.batchRows' => 1]);
    DB::table('import_batches')->where('id', $work->id)->update(['parse_attempts' => 2]);
    DB::statement('ALTER TABLE import_rows ADD CONSTRAINT fixture_reprocessing_stage_failure CHECK (processing_revision <> '.$work->processing_revision.' OR source_position < 3)');
    try {
        Fixture::deliver($work);
    } finally {
        DB::statement('ALTER TABLE import_rows DROP CONSTRAINT fixture_reprocessing_stage_failure');
    }
    expect(ImportRow::query()->staged($work)->count())->toBe(0);
    $work->refresh();
    expect($work->status)->toBe(ImportBatchStatus::Failed)
        ->and($work->reprocess_request_id)->toBe($id)
        ->and($work->failure_code)->toBe(ParsingFailure::Infrastructure)
        ->and(reprocessingPublications($work))->toBe(1)
        ->and(reprocessingAuditCount(AuditAction::ImportReprocessingFailed, $work))->toBe(1);
    $service = app(ManageImportReprocessing::class);
    $actor = $fixture->actor;
    $manage = app(ManageDataSources::class);
    $fixture->asMember(fn () => $manage->archive($actor, $work->data_source_id));
    expect(fn () => $fixture->asMember(fn () => $service->retry($actor, $work->data_source_id, $work->id, $id, $work->processing_revision, true)))
        ->toThrow(ValidationException::class);
    $fixture->asMember(fn () => $manage->restore($actor, $work->data_source_id));
    $retry = $fixture->asMember(fn () => $service->retry($actor, $work->data_source_id, $work->id, $id, $work->processing_revision, true));
    expect($retry->reprocess_request_id)->toBe($id)->and($retry->reprocess_revision)->toBeGreaterThan($work->reprocess_revision);
    // Retain the old Failed validation but leave this request in staged recovery for data-preserving teardown.
});

function admissionWorker(Fixture $fixture, string $requestId, User $actor): Process
{
    $batch = $fixture->batch;

    return new Process([
        PHP_BINARY, base_path('tests/Fixtures/Ingestion/start-reprocessing.php'), (string) $actor->id, (string) $batch->organization_id,
        (string) $batch->data_source_id, (string) $batch->id, (string) $batch->published_revision, (string) $batch->processing_revision, $requestId,
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test', 'DB_URL' => ''], timeout: 15);
}

function waitForAdmissionLocks(int $workers): void
{
    $deadline = microtime(true) + 8;
    do {
        DB::select('SELECT pg_stat_clear_snapshot()');
        $blocked = (int) DB::scalar("SELECT count(*) FROM pg_stat_activity WHERE application_name = 'ingestion-reprocessing-race' AND wait_event_type = 'Lock'");
        if ($blocked === $workers) {
            break;
        }
        usleep(30000);
    } while (microtime(true) < $deadline);
    expect($blocked)->toBe($workers);
}

it('serializes competing duplicate admissions across independent PostgreSQL sessions', function (): void {
    $fixture = Fixture::create(false);
    $id = (string) Str::uuid();
    $workers = [admissionWorker($fixture, $id, $fixture->actor), admissionWorker($fixture, $id, $fixture->actor)];
    try {
        DB::transaction(function () use ($fixture, $workers): void {
            DB::table('organizations')->where('id', $fixture->source->organization_id)->lockForUpdate()->first();
            foreach ($workers as $worker) {
                $worker->start();
            }
            waitForAdmissionLocks(2);
        });
        foreach ($workers as $worker) {
            expect($worker->wait())->toBe(0, $worker->getErrorOutput());
        }
        expect($workers[0]->getOutput())->toBe($workers[1]->getOutput())
            ->and(reprocessingAuditCount(AuditAction::ImportReprocessingStarted, $fixture->batch))->toBe(1);
    } finally {
        foreach ($workers as $worker) {
            $worker->stop();
        }
    }
});

it('serializes admission under the organization lock against competing state changes', function (string $boundary): void {
    $fixture = Fixture::create(false);
    $batch = $fixture->batch;
    $actor = $fixture->actor;
    $finance = new PersistenceFixture($actor, $fixture->source);
    $mapping = [
        'bindings' => ['transaction_date' => 1, 'amount' => 2, 'currency' => 3],
        'settings' => ['date_format' => 'Y-m-d', 'amount_mode' => 'signed', 'positive_direction' => 'credit'],
    ];
    $validation = $boundary === 'confirmation' ? $finance->validate($batch, false) : null;
    $batch->refresh();
    $admitting = $actor;
    if ($boundary === 'revocation') {
        $admitting = User::factory()->create();
        addTestMember($fixture->source->organization, $admitting, OrganizationRole::Admin);
    }
    $worker = admissionWorker($fixture, (string) Str::uuid(), $admitting);
    try {
        DB::transaction(function () use ($fixture, $batch, $actor, $admitting, $worker, $boundary, $validation, $mapping): void {
            DB::table('organizations')->where('id', $batch->organization_id)->lockForUpdate()->first();
            $worker->start();
            waitForAdmissionLocks(1);
            $fixture->asMember(function () use ($fixture, $batch, $actor, $admitting, $boundary, $validation, $mapping): void {
                $templates = app(ManageMappingTemplates::class);
                match ($boundary) {
                    'validation' => app(StartImportValidation::class)->execute($actor, $batch->id, (string) Str::uuid(), inlineMapping: $mapping),
                    'confirmation' => app(ConfirmImport::class)->execute($actor, $batch->id, $validation->id),
                    'mapping' => $templates->publishVersion($actor, $batch->data_source_id,
                        $templates->create($actor, $batch->data_source_id, 'Concurrent mapping')->id, $batch->id, $mapping),
                    'cancellation' => app(ManageImportBatchLifecycle::class)->cancel($actor, $batch->id),
                    'archival' => app(ManageDataSources::class)->archive($actor, $batch->data_source_id),
                    'revocation' => $fixture->source->organization->memberships()->where('user_id', $admitting->id)->delete(),
                };
            });
        });
        $expected = match ($boundary) {
            'mapping' => 0, 'revocation' => 4, default => 3
        };
        expect($worker->wait())->toBe($expected, $worker->getErrorOutput())
            ->and(reprocessingAuditCount(AuditAction::ImportReprocessingStarted, $batch))->toBe($boundary === 'mapping' ? 1 : 0);
        if ($boundary === 'mapping') {
            $version = MappingVersion::query()->sole();
            expect(fn () => $fixture->asMember(fn () => app(ManageMappingTemplates::class)
                ->publishVersion($actor, $batch->data_source_id, $version->mapping_template_id, $batch->id, $mapping)))
                ->toThrow(ValidationException::class);
        }
    } finally {
        $worker->stop();
    }
})->with(['validation', 'confirmation', 'mapping', 'cancellation', 'archival', 'revocation']);

it('rejects a saved mapping when the replacement publication changes the exact layout', function (): void {
    $fixture = Fixture::create(widerBlank: true);
    $batch = $fixture->batch;
    $actor = $fixture->actor;
    $version = $fixture->asMember(function () use ($batch, $actor) {
        $service = app(ManageMappingTemplates::class);
        $template = $service->create($actor, $batch->data_source_id, 'Legacy layout');

        return $service->publishVersion($actor, $batch->data_source_id, $template->id, $batch->id, [
            'bindings' => ['transaction_date' => 1, 'amount' => 2, 'currency' => 3],
            'settings' => ['date_format' => 'Y-m-d', 'amount_mode' => 'signed', 'positive_direction' => 'credit'],
        ]);
    });
    expect($batch->currentPublication()->parser_metadata['column_count'])->toBe(5);
    $work = $fixture->admit((string) Str::uuid());
    Fixture::deliver($work);
    expect($batch->refresh()->currentPublication()->parser_metadata['column_count'])->toBe(4);
    expect(fn () => $fixture->asMember(fn () => app(StartImportValidation::class)->execute(
        $actor, $batch->id, (string) Str::uuid(), $version->id,
    )))->toThrow(ValidationException::class, 'The file structure differs');
});
