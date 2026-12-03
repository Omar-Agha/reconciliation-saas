<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\ConfirmImport;
use App\Modules\Ingestion\Actions\ManageImportBatchLifecycle;
use App\Modules\Ingestion\Actions\StartImportValidation;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use App\Modules\Ingestion\Actions\UploadImportResult;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Jobs\ValidateImportBatch;
use App\Modules\Ingestion\Jobs\VerifyImportEvidence;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Queries\ImportBatchQuery;
use App\Modules\Ingestion\Storage\EvidenceException;
use App\Modules\Ingestion\Storage\UnreferencedEvidence;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Ingestion\PublishedImport;

const SYNTHETIC_IMPORT_CSV = "ref,amount\r\nA1,13.50\r\nA2,12.42\r\n";

beforeEach(function (): void {
    config(['ingestion.disk' => 'ingestion', 'ingestion.max_upload_bytes' => 26214400]);
    Storage::fake('ingestion');
});

function uploadTestEvidence(User $actor, DataSource $source, ?UploadedFile $file = null): UploadImportResult
{
    return app(UploadImportBatch::class)->execute(
        $actor,
        $source->organization_id,
        $source->id,
        $file ?? UploadedFile::fake()->createWithContent('evidence.csv', SYNTHETIC_IMPORT_CSV),
    );
}

function importSourceFor(User $owner): DataSource
{
    return DataSource::factory()->for(createTestOrganization($owner))->create();
}

it('stores exact original bytes privately and records immutable scoped evidence', function (): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    $input = UploadedFile::fake()->createWithContent('../../Original ledger.csv', SYNTHETIC_IMPORT_CSV);
    $result = uploadTestEvidence($owner, $source, $input);
    $batch = $result->batch;
    $disk = Storage::disk('ingestion');

    expect($result->created)->toBeTrue()
        ->and($batch->status)->toBe(ImportBatchStatus::Uploaded)
        ->and($batch->original_filename)->toBe('Original ledger.csv')
        ->and($batch->organization_id)->toBe($source->organization_id)
        ->and($batch->data_source_id)->toBe($source->id)
        ->and($batch->uploaded_by_user_id)->toBe($owner->id)
        ->and($batch->file_size)->toBe(strlen(SYNTHETIC_IMPORT_CSV))
        ->and($batch->file_sha256)->toBe(hash('sha256', SYNTHETIC_IMPORT_CSV))
        ->and($batch->object_key)->toMatch('#^originals/'.$source->organization_id.'/[0-9a-f-]{36}$#')
        ->and($disk->get($batch->object_key))->toBe(SYNTHETIC_IMPORT_CSV)
        ->and($disk->getVisibility($batch->object_key))->toBe('private');
    Storage::disk('public')->assertMissing($batch->object_key);
    expect($batch->toArray())->not->toHaveKeys(['object_key', 'storage_disk', 'file_sha256']);
    $this->assertDatabaseHas('audit_events', ['action' => AuditAction::ImportBatchCreated->value, 'actor_user_id' => $owner->id, 'organization_id' => $source->organization_id, 'target_id' => (string) $batch->id]);
    expect(AuditEvent::query()->where('action', AuditAction::ImportBatchCreated->value)->sole()->metadata)->toBe([]);
});

it('allows analysts to upload without granting owner or platform privileges', function (): void {
    $owner = User::factory()->create();
    $analyst = User::factory()->create();
    $viewer = User::factory()->create();
    $platform = User::factory()->platformAdministrator()->create();
    $source = importSourceFor($owner);
    $foreign = importSourceFor($owner);
    $organization = $source->organization;
    addTestMember($organization, $analyst, OrganizationRole::Analyst);
    addTestMember($organization, $viewer, OrganizationRole::Viewer);

    expect(uploadTestEvidence($analyst, $source)->created)->toBeTrue();
    expect(fn () => uploadTestEvidence($viewer, $source))->toThrow(AuthorizationException::class);
    expect(fn () => uploadTestEvidence($platform, $source))->toThrow(AuthorizationException::class);
    expect(fn () => app(UploadImportBatch::class)->execute($owner, $source->organization_id, $foreign->id, UploadedFile::fake()->createWithContent('x.csv', SYNTHETIC_IMPORT_CSV)))->toThrow(ModelNotFoundException::class);

    app(TenantContext::class)->runForMember($owner, $source->organization_id, fn () => app(ManageDataSources::class)->archive($owner, $source->id));
    expect(fn () => uploadTestEvidence($owner, $source))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('import_batches', 1);
    expect(Storage::disk('ingestion')->allFiles())->toHaveCount(1);
});

it('rejects invalid uploads before creating evidence or an audit record', function (string $name, string $content, int $limit): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    config(['ingestion.max_upload_bytes' => $limit]);

    expect(fn () => uploadTestEvidence($owner, $source, UploadedFile::fake()->createWithContent($name, $content)))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('import_batches', 0);
    $this->assertDatabaseMissing('audit_events', ['action' => AuditAction::ImportBatchCreated->value]);
    expect(Storage::disk('ingestion')->allFiles())->toBe([]);
})->with([
    'unsupported extension' => ['evidence.xls', SYNTHETIC_IMPORT_CSV, 1024],
    'binary CSV' => ['evidence.csv', "\x00\xff\x00\x93", 1024],
    'empty' => ['evidence.csv', '', 1024],
    'oversized' => ['evidence.csv', SYNTHETIC_IMPORT_CSV, 12],
    'malformed XLSX' => ['evidence.xlsx', SYNTHETIC_IMPORT_CSV, 1024],
]);

it('accepts a workbook container without opening worksheets and rejects generic ZIP files', function (): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    $path = tempnam(sys_get_temp_dir(), 'ingestion-test-');

    try {
        $zip = new ZipArchive;
        expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
        $zip->addFromString('ordinary.txt', 'synthetic');
        $zip->close();
        expect(fn () => uploadTestEvidence($owner, $source, new UploadedFile($path, 'ordinary.xlsx', test: true)))->toThrow(ValidationException::class);

        expect($zip->open($path, ZipArchive::OVERWRITE))->toBeTrue();
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('_rels/.rels', '<Relationships/>');
        $zip->addFromString('xl/workbook.xml', '<workbook/>');
        $zip->close();
        $batch = uploadTestEvidence($owner, $source, new UploadedFile($path, 'container.xlsx', 'text/plain', test: true))->batch;
        expect($batch->file_format)->toBe(ImportFileFormat::Xlsx)
            ->and(Storage::disk('ingestion')->get($batch->object_key))->toBe(file_get_contents($path));
    } finally {
        unlink($path);
    }
});

it('reuses unchanged canonical batches and isolates identical bytes across sources and organizations', function (): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    $sameOrganization = DataSource::factory()->for($source->organization)->create();
    $otherOrganization = importSourceFor($owner);
    $first = uploadTestEvidence($owner, $source)->batch;

    app(TenantContext::class)->runForMember($owner, $source->organization_id, fn () => app(ManageImportBatchLifecycle::class)->cancel($owner, $first->id));
    $repeat = uploadTestEvidence($owner, $source, UploadedFile::fake()->createWithContent('renamed.csv', SYNTHETIC_IMPORT_CSV));
    expect($repeat->created)->toBeFalse()
        ->and($repeat->batch->id)->toBe($first->id)
        ->and($repeat->batch->status)->toBe(ImportBatchStatus::Cancelled)
        ->and($repeat->batch->processing_revision)->toBe(2)
        ->and($repeat->batch->object_key)->toBe($first->object_key)
        ->and($repeat->batch->original_filename)->toBe('evidence.csv');
    expect(uploadTestEvidence($owner, $sameOrganization)->created)->toBeTrue();
    expect(uploadTestEvidence($owner, $otherOrganization)->created)->toBeTrue();
    $this->assertDatabaseCount('import_batches', 3);
    expect(AuditEvent::query()->where('action', AuditAction::ImportBatchCreated->value)->count())->toBe(3);
    expect(Storage::disk('ingestion')->allFiles())->toHaveCount(3);
});

it('coordinates overlapping uploads on independently connected PostgreSQL processes', function (bool $sameBytes): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    $files = [UploadedFile::fake()->createWithContent('concurrent.csv', SYNTHETIC_IMPORT_CSV),
        UploadedFile::fake()->createWithContent('concurrent.csv', $sameBytes ? SYNTHETIC_IMPORT_CSV : SYNTHETIC_IMPORT_CSV."A3,3.50\r\n")];
    $disk = Storage::disk('ingestion');
    $disk->makeDirectory('originals');
    $operations = [];

    DB::beginTransaction();

    try {
        DataSource::query()->lockForUpdate()->findOrFail($source->id);

        for ($i = 0; $i < 2; $i++) {
            $operation = new Process([
                PHP_BINARY, base_path('tests/Fixtures/upload-import-batch.php'), (string) $owner->id,
                (string) $source->organization_id, (string) $source->id, $files[$i]->getPathname(), $disk->path(''),
            ], base_path(), [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test', 'DB_URL' => '',
            ], timeout: 20);
            $operation->start();
            $operations[] = $operation;
        }

        $deadline = microtime(true) + 10;
        do {
            $candidates = $disk->allFiles('originals');
            if (count($candidates) === 2 || microtime(true) >= $deadline) {
                break;
            }
            usleep(25000);
        } while ($operations[0]->isRunning() && $operations[1]->isRunning());

        expect($candidates)->toHaveCount(2);
        // Even eligible candidates must be skipped while each registering writer holds its object lock.
        foreach ($candidates as $candidate) {
            expect(app(UnreferencedEvidence::class)->discard('ingestion', $candidate, PHP_INT_MAX))->toBeFalse();
        }
    } finally {
        DB::rollBack();
        foreach ($operations as $operation) {
            $operation->wait();
        }
    }

    $results = array_map(function (Process $operation): array {
        expect($operation->isSuccessful())->toBeTrue($operation->getErrorOutput());

        return json_decode($operation->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }, $operations);

    $expected = $sameBytes ? 1 : 2;
    expect(array_sum(array_column($results, 'created')))->toBe($expected)
        ->and(array_unique(array_column($results, 'id')))->toHaveCount($expected);
    $this->assertDatabaseCount('import_batches', $expected);
    expect($disk->allFiles())->toHaveCount($expected);
    expect(AuditEvent::query()->where('action', AuditAction::ImportBatchCreated->value)->count())->toBe($expected);
})->with(['identical bytes' => [true], 'different bytes' => [false]]);

it('rejects an upload after it races with archival on an independent connection', function (): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    $file = UploadedFile::fake()->createWithContent('concurrent.csv', SYNTHETIC_IMPORT_CSV);
    $disk = Storage::disk('ingestion');
    $operation = new Process([
        PHP_BINARY, base_path('tests/Fixtures/upload-import-batch.php'), (string) $owner->id,
        (string) $source->organization_id, (string) $source->id, $file->getPathname(), $disk->path(''),
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test', 'DB_URL' => ''], timeout: 20);

    try {
        DB::transaction(function () use ($owner, $source, $disk, $operation): void {
            DB::table('organizations')->where('id', $source->organization_id)->lockForUpdate()->first();
            $operation->start();
            $deadline = microtime(true) + 10;
            while ($disk->allFiles('originals') === [] && $operation->isRunning() && microtime(true) < $deadline) {
                usleep(25000);
            }
            expect($disk->allFiles('originals'))->toHaveCount(1);
            app(TenantContext::class)->runForMember($owner, $source->organization_id,
                fn () => app(ManageDataSources::class)->archive($owner, $source->id));
        });

        expect($operation->wait())->not->toBe(0)
            ->and($operation->getErrorOutput().$operation->getOutput())->toContain('Choose an active data source.')
            ->and($source->refresh()->isActive())->toBeFalse()
            ->and($disk->allFiles('originals'))->toBeEmpty();
        $this->assertDatabaseCount('import_batches', 0);
        expect(AuditEvent::query()->where('action', AuditAction::ImportBatchCreated->value)->count())->toBe(0);
    } finally {
        $operation->stop(0);
    }
});

it('enforces tenant qualified source references, digest uniqueness and protected evidence directly in PostgreSQL', function (): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    $foreign = importSourceFor($owner);
    $batch = uploadTestEvidence($owner, $source)->batch;
    $row = $batch->getAttributes();
    unset($row['id']);
    $row['object_key'] = 'originals/'.$source->organization_id.'/'.Str::uuid();

    expect(fn () => DB::table('import_batches')->insert($row))->toThrow(UniqueConstraintViolationException::class);
    $row['data_source_id'] = $foreign->id;
    expect(fn () => DB::table('import_batches')->insert($row))->toThrow(QueryException::class, 'import_batches_organization_id_data_source_id_foreign');
    expect(fn () => DB::table('import_batches')->where('id', $batch->id)->update(['file_size' => 123]))->toThrow(QueryException::class, 'Import batch evidence is immutable');
    expect(fn () => DB::table('import_batches')->where('id', $batch->id)->delete())->toThrow(QueryException::class, 'Registered import evidence cannot be deleted');
    Storage::disk('ingestion')->assertExists($batch->object_key);
    expect(fn () => DB::table('import_batches')->where('id', $batch->id)->update(['status' => 'normalized']))->toThrow(QueryException::class, 'import_batches_workflow');
    expect(fn () => $batch->fill(['status' => 'prepared']))->toThrow(MassAssignmentException::class);
});

it('rejects a serving disk and retains no successful batch after a partial write', function (): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    config(['ingestion.disk' => 'public']);
    expect(fn () => uploadTestEvidence($owner, $source))->toThrow(EvidenceException::class);

    config(['ingestion.disk' => 'ingestion']);
    $disk = Storage::disk('ingestion');
    $partial = Mockery::mock($disk)->shouldReceive('writeStream')->once()
        ->andReturnUsing(function (string $key) use ($disk): bool {
            $disk->put($key, 'truncated');

            return false;
        })->getMock();
    Storage::set('ingestion', $partial);

    expect(fn () => uploadTestEvidence($owner, $source))->toThrow(EvidenceException::class);
    $this->assertDatabaseCount('import_batches', 0);
    $this->assertDatabaseMissing('audit_events', ['action' => AuditAction::ImportBatchCreated->value]);
    expect($disk->allFiles())->toHaveCount(1);
    touch($disk->path($disk->allFiles()[0]), now()->subDays(2)->timestamp);
    clearstatcache();
    $this->artisan('ingestion:prune-orphans')->assertSuccessful();
    expect($disk->allFiles())->toBe([]);
});

it('compensates a verified write when database registration or audit fails', function (): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    DB::statement("ALTER TABLE audit_events ADD CONSTRAINT reject_upload_audit_for_test CHECK (action <> 'import_batch.created')");

    expect(fn () => uploadTestEvidence($owner, $source))->toThrow(RuntimeException::class, 'The upload could not be registered.');
    $this->assertDatabaseCount('import_batches', 0);
    expect(Storage::disk('ingestion')->allFiles())->toBe([]);
    $this->assertDatabaseMissing('audit_events', ['action' => AuditAction::ImportBatchCreated->value]);
});

it('prunes only aged unreferenced generated objects and preserves recent and canonical evidence', function (): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    $batch = uploadTestEvidence($owner, $source)->batch;
    $disk = Storage::disk('ingestion');
    $prefix = 'originals/'.$source->organization_id.'/';
    $old = $prefix.Str::uuid();
    $recent = $prefix.Str::uuid();
    $ignore = $prefix.'unmanaged.csv';
    foreach ([$old, $recent, $ignore] as $key) {
        $disk->put($key, 'synthetic');
    }
    foreach ([$old, $ignore, $batch->object_key] as $key) {
        touch($disk->path($key), now()->subDays(2)->timestamp);
    }
    clearstatcache();

    $this->artisan('ingestion:prune-orphans')->expectsOutput('Removed 1 unreferenced upload objects.')->assertSuccessful();
    $disk->assertMissing($old);
    $disk->assertExists([$recent, $ignore, $batch->object_key]);
});

it('downloads a verified snapshot for owners and admins and restricts original evidence by tenant and role', function (): void {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $analyst = User::factory()->create();
    $viewer = User::factory()->create();
    $platform = User::factory()->platformAdministrator()->create();
    $foreign = User::factory()->create();
    $source = importSourceFor($owner);
    $another = importSourceFor($foreign);
    $organization = $source->organization;

    addTestMember($organization, $admin, OrganizationRole::Admin);
    addTestMember($organization, $analyst, OrganizationRole::Analyst);
    addTestMember($organization, $viewer, OrganizationRole::Viewer);
    $batch = uploadTestEvidence($owner, $source, UploadedFile::fake()->createWithContent('résumé evidence.csv', SYNTHETIC_IMPORT_CSV))->batch;
    $path = '/app/'.$organization->id.'/import-batches/'.$batch->id.'/original';

    $this->get($path)->assertRedirect(route('login'));
    foreach ([$analyst, $viewer] as $member) {
        expect(app(TenantContext::class)->runForMember($member, $organization->id, fn () => app(ImportBatchQuery::class)->forActor($member)->sole()->id))->toBe($batch->id);
        $this->actingAs($member)->get($path)->assertForbidden();
    }
    $this->actingAs($platform)->get($path)->assertForbidden();
    $this->actingAs($foreign)->get($path)->assertForbidden();
    $this->get('/app/'.$another->organization_id.'/import-batches/'.$batch->id.'/original')->assertNotFound();

    foreach ([$owner, $admin] as $member) {
        $this->actingAs($member)->get($path)->assertOk()
            ->assertDownload('r_sum_evidence.csv')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Length', (string) strlen(SYNTHETIC_IMPORT_CSV))
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertStreamedContent(SYNTHETIC_IMPORT_CSV);
    }

    expect(AuditEvent::query()->where('action', AuditAction::ImportOriginalDownloaded->value)->count())->toBe(2);
    Storage::disk('ingestion')->delete($batch->object_key);
    $this->get($path)->assertGone();
    Storage::disk('ingestion')->put($batch->object_key, str_repeat('x', $batch->file_size));
    $this->get($path)->assertServiceUnavailable();
    expect(AuditEvent::query()->where('action', AuditAction::ImportOriginalDownloaded->value)->count())->toBe(2);
});

it('fences stale jobs, forbids arbitrary lifecycle transitions, and preserves cancellation evidence', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $source = importSourceFor($owner);
    addTestMember($source->organization, $viewer, OrganizationRole::Viewer);
    $batch = uploadTestEvidence($owner, $source)->batch;
    $context = app(TenantContext::class);
    $workflow = app(ManageImportBatchLifecycle::class);
    expect(fn () => ImportBatch::factory()->for($source)->create(['status' => ImportBatchStatus::Prepared, 'evidence_check_due_at' => null]))
        ->toThrow(QueryException::class, 'Batch state requires a matching validation revision');
    $candidate = PublishedImport::create($owner, $source, "date,amount,currency\n2024-01-03,12.3400,USD\n");
    $validation = $context->runForMember($owner, $source->organization_id, fn () => app(StartImportValidation::class)
        ->execute($owner, $candidate->id, (string) Str::uuid(), inlineMapping: [
            'bindings' => ['transaction_date' => 1, 'amount' => 2, 'currency' => 3],
            'settings' => ['date_format' => 'Y-m-d', 'amount_mode' => 'signed', 'positive_direction' => 'credit'],
        ]));
    Bus::dispatchSync(new ValidateImportBatch($validation->organization_id, $candidate->id, $validation->revision));
    $prepared = $context->runForMember($owner, $source->organization_id, fn () => app(ConfirmImport::class)
        ->execute($owner, $candidate->id, $validation->id));

    expect(fn () => $context->runForMember($viewer, $source->organization_id, fn () => $workflow->cancel($viewer, $batch->id)))->toThrow(AuthorizationException::class);
    $context->runForMember($owner, $source->organization_id, function () use ($owner, $workflow, $batch, $prepared): void {
        expect(fn () => $workflow->cancel($owner, $prepared->id))->toThrow(ValidationException::class);
        expect(fn () => $workflow->retry($owner, $batch->id))->toThrow(ValidationException::class);
        $cancelled = $workflow->cancel($owner, $batch->id);
        expect($cancelled->status)->toBe(ImportBatchStatus::Cancelled)->and($cancelled->processing_revision)->toBe(2);
        $workflow->cancel($owner, $batch->id);
    });

    Bus::dispatchSync(new VerifyImportEvidence($batch->organization_id, $batch->id, 1));
    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Cancelled);
    Storage::disk('ingestion')->assertExists($batch->object_key);
    $retried = $context->runForMember($owner, $source->organization_id, fn () => $workflow->retry($owner, $batch->id));
    expect($retried->status)->toBe(ImportBatchStatus::Uploaded)
        ->and($retried->processing_revision)->toBe(3)
        ->and($retried->evidence_verified_at)->not->toBeNull();
    expect(AuditEvent::query()->where('action', AuditAction::ImportBatchCancelled->value)->count())->toBe(1);
    $this->assertDatabaseHas('audit_events', ['action' => AuditAction::ImportBatchRetried->value, 'actor_user_id' => $owner->id]);
});

it('reattempts expired dispatch reservations and fails a missing original without a false processing result', function (): void {
    $owner = User::factory()->create();
    $source = importSourceFor($owner);
    $batch = uploadTestEvidence($owner, $source)->batch;
    Storage::disk('ingestion')->delete($batch->object_key);
    $fake = Bus::fake();
    $this->artisan('ingestion:verify-pending')->assertSuccessful();
    $this->artisan('ingestion:verify-pending')->assertSuccessful();
    $fake->assertDispatchedTimes(VerifyImportEvidence::class, 1);
    expect($batch->fresh()->evidence_check_due_at)->not->toBeNull();

    Bus::swap($fake->dispatcher);
    $this->travel(3)->minutes();
    $this->artisan('ingestion:verify-pending')->assertSuccessful();
    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Failed)
        ->and($batch->fresh()->failure_code)->toBe(EvidenceFailure::Missing)
        ->and($batch->fresh()->evidence_check_due_at)->toBeNull();
    $this->assertDatabaseHas('audit_events', ['action' => AuditAction::ImportBatchFailed->value, 'actor_label' => 'job:verify-import-evidence']);
    expect(uploadTestEvidence($owner, $source)->batch->status)->toBe(ImportBatchStatus::Failed);
    expect(fn () => app(TenantContext::class)->runForMember($owner, $source->organization_id, fn () => app(ManageImportBatchLifecycle::class)->retry($owner, $batch->id)))->toThrow(EvidenceException::class);

    Storage::disk('ingestion')->put($batch->object_key, SYNTHETIC_IMPORT_CSV);
    $recovered = app(TenantContext::class)->runForMember($owner, $source->organization_id, fn () => app(ManageImportBatchLifecycle::class)->retry($owner, $batch->id));
    expect($recovered->id)->toBe($batch->id)->and($recovered->status)->toBe(ImportBatchStatus::Uploaded);
    $this->assertDatabaseCount('import_batches', 1);
    expect(fn () => app(TenantContext::class)->organization())->toThrow(AuthorizationException::class);
});
