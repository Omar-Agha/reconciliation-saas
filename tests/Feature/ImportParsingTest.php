<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\InspectImportStructure;
use App\Modules\Ingestion\Actions\ManageImportBatchLifecycle;
use App\Modules\Ingestion\Actions\StartImportParsing;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Ingestion\Jobs\ParseImportBatch;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportParsePublication;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Dispatcher;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Ingestion\Workbook;

beforeEach(function (): void {
    Storage::fake('ingestion');
});

/** @return array{User, ImportBatch} */
function uploadParsingFixture(string $contents = "ref,amount\n0001,5.000\n0002,2.50\n0003,3.00\n"): array
{
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create();
    $batch = app(UploadImportBatch::class)->execute($owner, $source->organization_id, $source->id,
        UploadedFile::fake()->createWithContent('parse.csv', $contents))->batch;

    return [$owner, $batch];
}

function requestFixtureParse(User $actor, ImportBatch $batch, array $profile = ['header' => 1, 'delimiter' => ',']): ImportBatch
{
    return app(TenantContext::class)->runForMember($actor, $batch->organization_id, fn () => app(StartImportParsing::class)->execute($actor, $batch->id, $profile));
}

function executeFixtureParse(ImportBatch $batch): void
{
    Bus::dispatchSync(new ParseImportBatch($batch->organization_id, $batch->id, $batch->processing_revision));
}

function parsingAuditCount(AuditAction $action, ImportBatch $batch): int
{
    return AuditEvent::query()->where('organization_id', $batch->organization_id)
        ->where('target_id', (string) $batch->id)->where('action', $action->value)->count();
}

it('commits durable scheduling and atomically publishes immutable source rows and provenance', function (): void {
    [$owner, $batch] = uploadParsingFixture("ref,amount\n0001,5.000\n\n0002,\"line 1\nline 2\"\n");
    Bus::fake([ParseImportBatch::class]);
    $batch = requestFixtureParse($owner, $batch);
    expect($batch->status)->toBe(ImportBatchStatus::Parsing)
        ->and(requestFixtureParse($owner, $batch)->processing_revision)->toBe($batch->processing_revision);
    expect(fn () => requestFixtureParse($owner, $batch, ['header' => 2, 'delimiter' => ',']))->toThrow(ValidationException::class);
    Bus::assertNotDispatched(ParseImportBatch::class);
    $this->artisan('ingestion:parse-pending')->assertSuccessful();
    $this->artisan('ingestion:parse-pending')->assertSuccessful();
    Bus::assertDispatchedTimes(ParseImportBatch::class, 1);
    Bus::assertDispatched(ParseImportBatch::class, fn (ParseImportBatch $job): bool => $job->batchId === $batch->id
        && $job->organizationId === $batch->organization_id && $job->revision === $batch->processing_revision);
    Bus::swap(app(Dispatcher::class));

    executeFixtureParse($batch);
    executeFixtureParse($batch);
    $rows = ImportRow::query()->published($batch->organization_id, $batch->id)->orderBy('source_position')->get();
    $publication = $batch->refresh()->currentPublication();
    expect($publication->metadata())->toEqual($batch->parser_metadata)
        ->and($publication->parser_config)->toBe($batch->parser_config)
        ->and($publication->file_sha256)->toBe($batch->file_sha256)
        ->and($publication->file_size)->toBe($batch->file_size)
        ->and($publication->actor_label)->toBe('job:parse-import-batch')
        ->and($publication->published_at)->not->toBeNull()
        ->and($publication->evidence_verified_at->equalTo($batch->evidence_verified_at))->toBeTrue()
        ->and(ImportParsePublication::query()->count())->toBe(1);
    expect($rows->pluck('source_position')->all())->toBe([2, 4])
        ->and([$rows[1]->first_line, $rows[1]->last_line])->toBe([4, 5])
        ->and($rows[0]->cells[0]['value'])->toBe('0001')
        ->and($rows[0]->cells[1]['value'])->toBe('5.000')
        ->and($batch->refresh()->status)->toBe(ImportBatchStatus::AwaitingMapping)
        ->and($batch->parser_metadata['record_count'])->toBe(2)
        ->and($batch->published_revision)->toBe($batch->processing_revision)
        ->and(parsingAuditCount(AuditAction::ImportBatchParsed, $batch))->toBe(1)
        ->and($batch->toArray())->not->toHaveKeys(['parser_metadata', 'parser_config'])
        ->and($rows[0]->toArray())->not->toHaveKey('cells');
    expect(fn () => app(TenantContext::class)->organization())->toThrow(AuthorizationException::class);
    expect(fn () => $batch->fill(['status' => 'uploaded']))->toThrow(MassAssignmentException::class);
    expect(fn () => DB::table('import_rows')->where('id', $rows[0]->id)->update(['cells' => '[]']))->toThrow(QueryException::class);
    expect(fn () => DB::table('import_rows')->where('id', $rows[0]->id)->delete())->toThrow(QueryException::class);
    expect(fn () => DB::table('import_batches')->where('id', $batch->id)->update(['parser_metadata' => '{}']))->toThrow(QueryException::class);
    expect(fn () => requestFixtureParse($owner, $batch))->toThrow(ValidationException::class);
});

it('inspects CSV options without persisting rows or exposing source values', function (): void {
    [$owner, $batch] = uploadParsingFixture("ledger;amount\n0001;100.00\n");
    $viewer = User::factory()->create();
    addTestMember($batch->organization, $viewer, OrganizationRole::Viewer);
    $inspect = fn (User $actor): array => app(TenantContext::class)->runForMember($actor, $batch->organization_id,
        fn () => app(InspectImportStructure::class)->execute($actor, $batch->id));
    expect($inspect($owner)['csv_candidates'][1])->toBe(['delimiter' => ';', 'header' => 1, 'sampled_records' => 2, 'consistent_width' => true]);
    expect(fn () => $inspect($viewer))->toThrow(AuthorizationException::class);
    expect(ImportRow::query()->count())->toBe(0);
});

it('publishes the selected XLSX worksheet from the original private snapshot', function (): void {
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create();
    $workbook = Workbook::create(multiple: true);
    try {
        $batch = app(UploadImportBatch::class)->execute($owner, $source->organization_id, $source->id,
            new UploadedFile(stream_get_meta_data($workbook)['uri'], 'ledger.xlsx', test: true))->batch;
        expect(app(TenantContext::class)->runForMember($owner, $batch->organization_id,
            fn () => app(InspectImportStructure::class)->execute($owner, $batch->id)))
            ->toBe(['format' => 'xlsx', 'worksheets' => ['Ledger', 'Other']]);
        $batch = requestFixtureParse($owner, $batch, ['header' => 1, 'worksheet' => 'Ledger']);
        executeFixtureParse($batch);
        $row = ImportRow::query()->published($batch->organization_id, $batch->id)->sole();
        expect($row->source_position)->toBe(3)
            ->and($row->cells[1]['value'])->toBe('0.1000000000000000001')
            ->and($batch->refresh()->parser_metadata['worksheet']['name'])->toBe('Ledger')
            ->and($batch->parser_metadata['date_system'])->toBe('1904')
            ->and($batch->currentPublication()->record_count)->toBe(1)
            ->and($batch->currentPublication()->parser_config)->toEqual(['header' => 1, 'worksheet' => 'Ledger']);
    } finally {
        fclose($workbook);
    }
});

it('fences parsing by role, membership, source state and tenant-consistent foreign keys', function (): void {
    [$owner, $batch] = uploadParsingFixture();
    $viewer = User::factory()->create();
    $analyst = User::factory()->create();
    $platform = User::factory()->platformAdministrator()->create();
    $foreign = createTestOrganization($owner, 'Foreign Synthetic');
    addTestMember($batch->organization, $viewer, OrganizationRole::Viewer);
    addTestMember($batch->organization, $analyst, OrganizationRole::Analyst);
    expect(fn () => requestFixtureParse($viewer, $batch))->toThrow(AuthorizationException::class);
    expect(fn () => requestFixtureParse($platform, $batch))->toThrow(AuthorizationException::class);
    expect(fn () => app(TenantContext::class)->runForMember($owner, $foreign->id, fn () => app(StartImportParsing::class)
        ->execute($owner, $batch->id, ['header' => 1, 'delimiter' => ','])))->toThrow(ModelNotFoundException::class);
    app(TenantContext::class)->runForMember($owner, $batch->organization_id, fn () => app(ManageDataSources::class)->archive($owner, $batch->data_source_id));
    expect(fn () => requestFixtureParse($analyst, $batch))->toThrow(ValidationException::class);
    app(TenantContext::class)->runForMember($owner, $batch->organization_id, fn () => app(ManageDataSources::class)->restore($owner, $batch->data_source_id));
    $batch = requestFixtureParse($analyst, $batch);
    Bus::dispatchSync(new ParseImportBatch($foreign->id, $batch->id, $batch->processing_revision));
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Parsing);
    expect(fn () => DB::table('import_rows')->insert(['organization_id' => $foreign->id, 'import_batch_id' => $batch->id,
        'processing_revision' => $batch->processing_revision, 'source_position' => 2, 'cells' => '[]']))->toThrow(QueryException::class, 'foreign key constraint');
    executeFixtureParse($batch);
    expect(ImportRow::query()->published($foreign->id, $batch->id)->count())->toBe(0);
});

it('fails safely on missing or same-size corrupted original bytes', function (bool $missing, EvidenceFailure $failure): void {
    [$owner, $batch] = uploadParsingFixture();
    $batch = requestFixtureParse($owner, $batch);
    $disk = Storage::disk('ingestion');
    if ($missing) {
        $disk->delete($batch->object_key);
    } else {
        $disk->put($batch->object_key, str_repeat('x', $batch->file_size));
    }
    executeFixtureParse($batch);
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Failed)
        ->and($batch->failure_code)->toBe($failure)
        ->and(ImportRow::query()->count())->toBe(0)
        ->and(parsingAuditCount(AuditAction::ImportBatchFailed, $batch))->toBe(1)
        ->and(parsingAuditCount(AuditAction::ImportBatchParsed, $batch))->toBe(0);
    expect(fn () => app(TenantContext::class)->organization())->toThrow(AuthorizationException::class);
})->with([[true, EvidenceFailure::Missing], [false, EvidenceFailure::Mismatch]]);

it('records structural failure without values or stale staging and allows an explicit profile reset', function (): void {
    [$owner, $batch] = uploadParsingFixture("ref,amount\nA,5\nB,4\nC,\"bad");
    config(['ingestion.parsing.batchRows' => 1]);
    $batch = requestFixtureParse($owner, $batch);
    executeFixtureParse($batch);
    expect($batch->refresh()->failure_code)->toBe(ParsingFailure::Malformed)
        ->and(ImportRow::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', AuditAction::ImportBatchFailed->value)->sole()->metadata)
        ->toBe(['failure_code' => 'parse_malformed']);
    $reset = app(TenantContext::class)->runForMember($owner, $batch->organization_id,
        fn () => app(ManageImportBatchLifecycle::class)->retry($owner, $batch->id, resetProfile: true));
    expect($reset->status)->toBe(ImportBatchStatus::Uploaded)->and($reset->parser_config)->toBeNull();
    Storage::disk('ingestion')->assertExists($batch->object_key);
});

it('keeps partial rows unpublished across insert and audit failures and converges on retry', function (string $table, string $constraint): void {
    [$owner, $batch] = uploadParsingFixture();
    config(['ingestion.parsing.batchRows' => 1]);
    $batch = requestFixtureParse($owner, $batch);
    DB::statement("ALTER TABLE {$table} ADD CONSTRAINT fixture_parse_fault CHECK ({$constraint})");
    try {
        executeFixtureParse($batch);
        expect($batch->refresh()->status)->toBe(ImportBatchStatus::Parsing)
            ->and($batch->parse_attempt_token)->toBeNull()
            ->and(ImportRow::query()->count())->toBeGreaterThan(0)
            ->and(ImportRow::query()->published($batch->organization_id, $batch->id)->count())->toBe(0)
            ->and(ImportParsePublication::query()->count())->toBe(0)
            ->and(parsingAuditCount(AuditAction::ImportBatchParsed, $batch))->toBe(0);
    } finally {
        DB::statement("ALTER TABLE {$table} DROP CONSTRAINT fixture_parse_fault");
    }
    executeFixtureParse($batch);
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::AwaitingMapping)
        ->and($batch->parse_attempts)->toBe(2)
        ->and(ImportRow::query()->published($batch->organization_id, $batch->id)->count())->toBe(3)
        ->and(ImportParsePublication::query()->sole()->record_count)->toBe(3)
        ->and(parsingAuditCount(AuditAction::ImportBatchParsed, $batch))->toBe(1);
})->with([
    ['import_rows', 'source_position < 3'],
    ['audit_events', "action <> 'import_batch.parsed'"],
    ['import_parse_publications', 'record_count = 0'],
]);

it('separates active claims across processes and recovers after interruption or authorised cancellation', function (string $boundary): void {
    [$owner, $batch] = uploadParsingFixture();
    $old = requestFixtureParse($owner, $batch);
    $disk = Storage::disk('ingestion');
    $disk->makeDirectory('parse-fixture');
    $barrier = $disk->path('parse-fixture');
    $worker = new Process([
        PHP_BINARY, base_path('tests/Fixtures/parse-import-batch.php'), (string) $old->organization_id,
        (string) $old->id, (string) $old->processing_revision, $disk->path(''), $barrier,
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test', 'DB_URL' => ''], timeout: 20);
    $worker->start();
    try {
        $deadline = microtime(true) + 10;
        while (! file_exists($barrier.'/ready') && $worker->isRunning() && microtime(true) < $deadline) {
            usleep(25000);
            clearstatcache();
        }
        expect(file_exists($barrier.'/ready'))->toBeTrue($worker->getErrorOutput());
        expect(ImportRow::query()->count())->toBe(1)
            ->and(ImportRow::query()->published($old->organization_id, $old->id)->count())->toBe(0)
            ->and(ImportParsePublication::query()->count())->toBe(0);
        executeFixtureParse($old);
        expect($batch->refresh()->parse_attempts)->toBe(1);
        if ($boundary === 'cancel') {
            $batch = app(TenantContext::class)->runForMember($owner, $old->organization_id,
                fn () => app(ManageImportBatchLifecycle::class)->cancel($owner, $old->id));
            touch($barrier.'/release');
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
            expect($batch->refresh()->status)->toBe(ImportBatchStatus::Cancelled)
                ->and(ImportRow::query()->count())->toBe(0)
                ->and(parsingAuditCount(AuditAction::ImportBatchParsed, $batch))->toBe(0);
            $batch = app(TenantContext::class)->runForMember($owner, $old->organization_id,
                fn () => app(ManageImportBatchLifecycle::class)->retry($owner, $old->id));
            expect($batch->processing_revision)->not->toBe($old->processing_revision);
            executeFixtureParse($old);
            expect($batch->refresh()->parse_attempts)->toBe(0);
        } else {
            if ($boundary === 'terminate') {
                $worker->stop(0, 9);
            }
            DB::table('import_batches')->where('id', $old->id)->update(['parse_lease_until' => now()->subSecond(), 'parse_due_at' => now()->subSecond()]);
        }
        executeFixtureParse($batch);
        if ($boundary === 'expire') {
            touch($barrier.'/release');
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
        }
        expect($batch->refresh()->status)->toBe(ImportBatchStatus::AwaitingMapping)
            ->and(ImportRow::query()->count())->toBe(3)
            ->and(parsingAuditCount(AuditAction::ImportBatchParsed, $batch))->toBe(1);
        $disk->assertExists($batch->object_key);
    } finally {
        $worker->stop(0, 9);
        $disk->deleteDirectory('parse-fixture');
    }
})->with(['interruption' => ['terminate'], 'cancellation' => ['cancel'], 'expired claim' => ['expire']]);

it('stops automatic recovery after the third infrastructure failure and permits an explicit retry', function (): void {
    [$owner, $batch] = uploadParsingFixture();
    $batch = requestFixtureParse($owner, $batch);
    DB::statement('ALTER TABLE import_rows ADD CONSTRAINT fixture_parse_fault CHECK (source_position < 2)');
    try {
        for ($i = 1; $i <= 3; $i++) {
            executeFixtureParse($batch);
        }
        expect($batch->refresh()->failure_code)->toBe(ParsingFailure::Infrastructure)
            ->and($batch->parse_attempts)->toBe(3)
            ->and($batch->parse_due_at)->toBeNull()
            ->and(parsingAuditCount(AuditAction::ImportBatchFailed, $batch))->toBe(1);
    } finally {
        DB::statement('ALTER TABLE import_rows DROP CONSTRAINT fixture_parse_fault');
    }

    $batch = app(TenantContext::class)->runForMember($owner, $batch->organization_id,
        fn () => app(ManageImportBatchLifecycle::class)->retry($owner, $batch->id));
    executeFixtureParse($batch);
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::AwaitingMapping)
        ->and($batch->parse_attempts)->toBe(1);
});
