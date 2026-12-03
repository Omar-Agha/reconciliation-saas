<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\ConfirmImport;
use App\Modules\Ingestion\Actions\ManageImportBatchLifecycle;
use App\Modules\Ingestion\Actions\ManageMappingTemplates;
use App\Modules\Ingestion\Actions\StartImportValidation;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Jobs\ValidateImportBatch;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Models\ImportValidationError;
use App\Modules\Ingestion\Queries\ImportValidationQuery;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Dispatcher;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Ingestion\PublishedImport;
use Tests\Fixtures\Ingestion\Workbook;

beforeEach(function (): void {
    Storage::fake('ingestion');
});

function asImportMember(User $actor, ImportBatch $batch, Closure $callback): mixed
{
    return app(TenantContext::class)->runForMember($actor, $batch->organization_id, $callback);
}

/** @return array{User,ImportBatch} */
function validationFixture(string $contents = "date,amount,currency,id\n2024-01-03,12.3400,USD,0001\n"): array
{
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create();

    return [$owner, PublishedImport::create($owner, $source, $contents)];
}

function validationMapping(array $settings = [], array $bindings = []): array
{
    return [
        'bindings' => $bindings + ['transaction_date' => 1, 'amount' => 2, 'currency' => 3],
        'settings' => $settings + ['date_format' => 'Y-m-d', 'amount_mode' => 'signed', 'positive_direction' => 'credit'],
    ];
}

function submitImportValidation(User $actor, ImportBatch $batch, ?array $inline = null, ?int $version = null, ?string $key = null, array $overrides = []): ImportValidation
{
    return asImportMember($actor, $batch, fn () => app(StartImportValidation::class)->execute(
        $actor, $batch->id, $key ?? (string) Str::uuid(), $version,
        $version === null ? ($inline ?? validationMapping()) : null, $overrides,
    ));
}

function runFixtureValidation(ImportValidation $validation): void
{
    Bus::dispatchSync(new ValidateImportBatch($validation->organization_id, $validation->import_batch_id, $validation->revision));
}

function confirmFixtureValidation(User $actor, ImportBatch $batch, int $validationId): ImportBatch
{
    return asImportMember($actor, $batch, fn () => app(ConfirmImport::class)->execute($actor, $batch->id, $validationId));
}

function validationAuditCount(AuditAction $action, int $targetId): int
{
    return AuditEvent::query()->where('target_id', (string) $targetId)->where('action', $action->value)->count();
}

it('publishes ordered immutable mapping versions for one source and rejects incompatible structures', function (): void {
    [$owner, $batch] = validationFixture("label,label,,id\n2024-01-03,12.3400,USD,0001\n");
    $service = app(ManageMappingTemplates::class);
    $template = asImportMember($owner, $batch, fn () => $service->create($owner, $batch->data_source_id, ' Ledger columns '));
    $publish = fn (array $map) => asImportMember($owner, $batch, fn () => $service->publishVersion($owner, $batch->data_source_id, $template->id, $batch->id, $map));
    $v1 = $publish(validationMapping());
    $v2 = $publish(validationMapping(bindings: ['external_id' => 4]));
    expect($template->name)->toBe('Ledger columns')->and($v1->version_number)->toBe(1)->and($v2->version_number)->toBe(2)
        ->and($v1->configuration['bindings'])->not->toHaveKey('external_id')
        ->and($v1->structure_signature)->toBe($v2->structure_signature)
        ->and(validationAuditCount(AuditAction::MappingVersionCreated, $v2->id))->toBe(1);
    expect(fn () => DB::table('mapping_versions')->where('id', $v1->id)->update(['configuration' => '{}']))->toThrow(QueryException::class);
    expect(fn () => DB::table('mapping_versions')->where('id', $v1->id)->delete())->toThrow(QueryException::class);
    expect(fn () => $publish(validationMapping(bindings: ['external_id' => 5])))->toThrow(ValidationException::class);
    expect(fn () => $publish(validationMapping(bindings: ['external_id' => 2])))->toThrow(ValidationException::class);
    expect(fn () => $publish(['bindings' => ['amount' => 2, 'currency' => 3], 'settings' => validationMapping()['settings']]))->toThrow(ValidationException::class);

    $reordered = PublishedImport::create($owner, $batch->dataSource, "label,,label,id\n2024-01-03,USD,12.3400,0001\n");
    $other = DataSource::factory()->for($batch->organization)->create();
    $foreignSource = PublishedImport::create($owner, $other, "label,label,,id\n2024-01-03,12.3400,USD,0001\n");
    expect(fn () => submitImportValidation($owner, $reordered, version: $v1->id))->toThrow(ValidationException::class);
    expect(fn () => submitImportValidation($owner, $foreignSource, version: $v1->id))->toThrow(ModelNotFoundException::class);
    $validation = submitImportValidation($owner, $batch, version: $v2->id);
    asImportMember($owner, $batch, fn () => $service->archive($owner, $batch->data_source_id, $template->id));
    runFixtureValidation($validation);
    expect($validation->refresh()->status)->toBe(ValidationStatus::Passed);
    expect(fn () => submitImportValidation($owner, $batch, version: $v2->id))->toThrow(ValidationException::class);
});

it('pins explicitly selected source defaults and batch overrides across changes', function (): void {
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create(['default_currency' => 'EUR', 'timezone' => 'America/New_York']);
    $batch = PublishedImport::create($owner, $source, "date,amount\n2024-03-10 03:30:00,0000.3000\n");
    $map = [
        'bindings' => ['transaction_date' => 1, 'amount' => 2],
        'settings' => ['date_format' => 'Y-m-d H:i:s', 'amount_mode' => 'signed', 'positive_direction' => 'debit',
            'currency' => 'source', 'timezone' => 'source'],
    ];
    $validation = submitImportValidation($owner, $batch, $map, overrides: ['currency' => 'CHF']);
    $source->update(['default_currency' => 'JPY', 'timezone' => 'UTC']);
    runFixtureValidation($validation);
    $validation->refresh();
    expect($validation->status)->toBe(ValidationStatus::Passed)
        ->and($validation->effective_settings['timezone'])->toBe('America/New_York')
        ->and($validation->effective_settings['currency'])->toBe('CHF')
        ->and($validation->effective_settings['timezone_transitions'])->not->toBeEmpty()
        ->and($validation->toArray())->not->toHaveKeys(['effective_settings', 'inline_mapping']);
    expect(fn () => DB::table('import_validations')->where('id', $validation->id)->update(['effective_settings' => '{}']))->toThrow(QueryException::class);
});

it('publishes complete counts, caps safe diagnostic details, and preserves corrected validation history', function (): void {
    [$owner, $batch] = validationFixture("date,amount,currency,id,notes\n2024-01-03,12.3400,USD,0001,sensitive-note\n2024-01-04,3,EUR,0001\n2024-01-05,1,USD,0002,extra\n");
    config(['ingestion.validation.detail_rows' => 1]);
    $key = (string) Str::uuid();
    $map = validationMapping(['stable_external_id' => true], ['external_id' => 4]);
    Bus::fake([ValidateImportBatch::class]);
    $first = submitImportValidation($owner, $batch, $map, key: $key);
    expect(submitImportValidation($owner, $batch, $map, key: $key)->id)->toBe($first->id);
    expect(fn () => submitImportValidation($owner, $batch, validationMapping(), key: $key))->toThrow(ValidationException::class);
    $this->artisan('ingestion:validate-pending')->assertSuccessful();
    $this->artisan('ingestion:validate-pending')->assertSuccessful();
    Bus::assertDispatchedTimes(ValidateImportBatch::class, 1);
    Bus::swap(app(Dispatcher::class));

    runFixtureValidation($first);
    runFixtureValidation($first);
    expect($first->refresh()->status)->toBe(ValidationStatus::Invalid)
        ->and($first->summary)->toMatchArray(['inspected' => 3, 'valid' => 1, 'invalid' => 2,
            'blocking_errors' => 2, 'warnings' => 1, 'retained_rows' => 1, 'details_truncated' => true])
        ->and($batch->refresh()->status)->toBe(ImportBatchStatus::AwaitingMapping)
        ->and(validationAuditCount(AuditAction::ImportValidationCompleted, $first->id))->toBe(1);
    $diagnostics = asImportMember($owner, $batch, fn () => app(ImportValidationQuery::class)->diagnostics($owner, $batch->id, $first->id));
    expect($diagnostics->items()[0]['source_position'])->toBe(2)
        ->and($diagnostics->items()[0]['issues'][0])->toMatchArray(['code' => 'row.repeated_source_identifier', 'column' => 4, 'field' => 'external_id'])
        ->and(json_encode($diagnostics->items()))->not->toContain('sensitive-note');
    expect(fn () => confirmFixtureValidation($owner, $batch, $first->id))->toThrow(ValidationException::class);
    expect(fn () => DB::table('import_validation_errors')->where('import_validation_id', $first->id)->delete())->toThrow(QueryException::class);

    $second = submitImportValidation($owner, $batch, validationMapping());
    runFixtureValidation($second);
    expect($second->refresh()->summary)->toMatchArray(['inspected' => 3, 'valid' => 3, 'invalid' => 0, 'blocking_errors' => 0, 'warnings' => 1]);
    expect(fn () => confirmFixtureValidation($owner, $batch, $first->id))->toThrow(ValidationException::class);
    expect(confirmFixtureValidation($owner, $batch, $second->id)->status)->toBe(ImportBatchStatus::Prepared)
        ->and($first->refresh()->status)->toBe(ValidationStatus::Invalid)
        ->and($batch->refresh()->confirmed_by_user_id)->toBe($owner->id);
    confirmFixtureValidation($owner, $batch, $second->id);
    expect(validationAuditCount(AuditAction::ImportBatchPrepared, $batch->id))->toBe(1);
    expect(fn () => submitImportValidation($owner, $batch))->toThrow(ValidationException::class);
    expect(fn () => DB::table('import_batches')->where('id', $batch->id)->update(['confirmed_at' => now()->addDay()]))->toThrow(QueryException::class);
});

it('blocks required and optional mapped XLSX formulas and errors while leaving unmapped formulas inert', function (): void {
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create();
    $rows = Workbook::HEADER
        .'<row r="2"><c r="A2" s="1"><v>45123</v></c><c r="B2"><f>20+3</f><v>23</v></c><c r="C2"><f>1+2</f><v>3</v></c><c r="D2" t="e"><v>#N/A</v></c></row>'
        .'<row r="3"><c r="A3" s="1"><v>45124</v></c><c r="B3"><v>0.1000000000000000001</v></c><c r="D3"><f>20+3</f><v>23</v></c></row>';
    $xlsx = Workbook::create($rows);
    try {
        $batch = PublishedImport::create($owner, $source, new UploadedFile(stream_get_meta_data($xlsx)['uri'], 'ledger.xlsx', test: true));
    } finally {
        fclose($xlsx);
    }

    $maps = [
        'bindings' => ['transaction_date' => 1, 'amount' => 2, 'fee' => 3, 'description' => 4],
        'settings' => ['date_format' => 'excel_serial', 'amount_mode' => 'signed', 'positive_direction' => 'credit', 'currency' => 'USD'],
    ];
    $first = submitImportValidation($owner, $batch, $maps);
    runFixtureValidation($first);
    $byRow = ImportValidationError::query()->where('import_validation_id', $first->id)->orderBy('import_row_id')->get();
    expect($first->refresh()->summary)->toMatchArray(['invalid' => 2, 'blocking_errors' => 4])
        ->and(array_column($byRow[0]->issues, 'code'))->toBe(['row.formula_not_supported', 'row.formula_not_supported', 'row.spreadsheet_error'])
        ->and($byRow[1]->issues[0]['field'])->toBe('description');

    unset($maps['bindings']['description'], $maps['bindings']['fee']);
    $second = submitImportValidation($owner, $batch, $maps);
    runFixtureValidation($second);
    expect($second->refresh()->summary)->toMatchArray(['invalid' => 1, 'valid' => 1, 'blocking_errors' => 1])
        ->and(ImportRow::query()->published($batch->organization_id, $batch->id)->orderBy('source_position')->first()->cells[1])
        ->toBe(['type' => 'formula', 'value' => null, 'column' => 2]);
});

it('fences tenant operations, allows only permitted roles and denies archived-source confirmation', function (): void {
    [$owner, $batch] = validationFixture();
    $analyst = User::factory()->create();
    $viewer = User::factory()->create();
    $platform = User::factory()->platformAdministrator()->create();
    $foreign = createTestOrganization($owner, 'Foreign Synthetic Validation');
    addTestMember($batch->organization, $analyst, OrganizationRole::Analyst);
    addTestMember($batch->organization, $viewer, OrganizationRole::Viewer);
    expect(fn () => submitImportValidation($viewer, $batch))->toThrow(AuthorizationException::class);
    expect(fn () => submitImportValidation($platform, $batch))->toThrow(AuthorizationException::class);
    expect(fn () => asImportMember($analyst, $batch, fn () => app(ManageMappingTemplates::class)->create($analyst, $batch->data_source_id, 'Denied')))
        ->toThrow(AuthorizationException::class);
    $validation = submitImportValidation($analyst, $batch);
    Bus::dispatchSync(new ValidateImportBatch($foreign->id, $batch->id, $validation->revision));
    expect($validation->refresh()->status)->toBe(ValidationStatus::Pending);
    $row = ImportRow::query()->published($batch->organization_id, $batch->id)->sole();
    expect(fn () => DB::table('import_validation_errors')->insert(['organization_id' => $foreign->id, 'import_batch_id' => $batch->id,
        'import_validation_id' => $validation->id, 'parsing_revision' => $validation->parsing_revision, 'import_row_id' => $row->id,
        'issues' => '[{"code":"row.invalid_amount"}]']))->toThrow(QueryException::class, 'foreign key constraint');
    runFixtureValidation($validation);

    expect(fn () => confirmFixtureValidation($viewer, $batch, $validation->id))->toThrow(AuthorizationException::class);
    expect(fn () => confirmFixtureValidation($platform, $batch, $validation->id))->toThrow(AuthorizationException::class);
    expect(fn () => app(TenantContext::class)->runForMember($owner, $foreign->id, fn () => app(ConfirmImport::class)->execute($owner, $batch->id, $validation->id)))
        ->toThrow(ModelNotFoundException::class);
    asImportMember($owner, $batch, fn () => app(ManageDataSources::class)->archive($owner, $batch->data_source_id));
    expect(fn () => confirmFixtureValidation($analyst, $batch, $validation->id))->toThrow(ValidationException::class);
    asImportMember($owner, $batch, fn () => app(ManageDataSources::class)->restore($owner, $batch->data_source_id));
    expect(confirmFixtureValidation($analyst, $batch, $validation->id)->status)->toBe(ImportBatchStatus::Prepared);
    expect(fn () => app(TenantContext::class)->organization())->toThrow(AuthorizationException::class);
});

it('rejects empty datasets and counts the batch diagnostic without inventing a row', function (): void {
    [$owner, $batch] = validationFixture("date,amount,currency,id\n");
    $validation = submitImportValidation($owner, $batch);
    runFixtureValidation($validation);
    expect($validation->refresh()->summary)->toMatchArray(['inspected' => 0, 'valid' => 0, 'invalid' => 0, 'blocking_errors' => 1,
        'batch_code' => 'validation.empty_dataset', 'retained_rows' => 0]);
    expect(fn () => confirmFixtureValidation($owner, $batch, $validation->id))->toThrow(ValidationException::class);
});

it('rolls back publication or confirmation if the matching audit write fails', function (): void {
    [$owner, $batch] = validationFixture("date,amount,currency,id\n2024-01-03,12.3400,USD\n");
    $validation = submitImportValidation($owner, $batch);
    DB::statement("ALTER TABLE audit_events ADD CONSTRAINT validation_fixture_audit CHECK (action NOT IN ('import_validation.completed', 'import_batch.prepared'))");
    try {
        runFixtureValidation($validation);
        expect($validation->refresh()->status)->toBe(ValidationStatus::Pending)->and($validation->summary)->toBeNull()
            ->and(ImportValidationError::query()->where('import_validation_id', $validation->id)->count())->toBe(1);
        expect(fn () => asImportMember($owner, $batch, fn () => app(ImportValidationQuery::class)->diagnostics($owner, $batch->id, $validation->id)))
            ->toThrow(ModelNotFoundException::class);
    } finally {
        DB::statement('ALTER TABLE audit_events DROP CONSTRAINT validation_fixture_audit');
    }
    runFixtureValidation($validation);
    expect($validation->refresh()->status)->toBe(ValidationStatus::Passed)
        ->and(ImportValidationError::query()->where('import_validation_id', $validation->id)->count())->toBe(1)
        ->and(validationAuditCount(AuditAction::ImportValidationCompleted, $validation->id))->toBe(1);
    DB::statement("ALTER TABLE audit_events ADD CONSTRAINT confirmation_fixture_audit CHECK (action <> 'import_batch.prepared')");
    try {
        expect(fn () => confirmFixtureValidation($owner, $batch, $validation->id))->toThrow(QueryException::class);
        expect($batch->refresh()->status)->toBe(ImportBatchStatus::Ready)->and($batch->confirmed_at)->toBeNull();
    } finally {
        DB::statement('ALTER TABLE audit_events DROP CONSTRAINT confirmation_fixture_audit');
    }

    expect(confirmFixtureValidation($owner, $batch, $validation->id)->status)->toBe(ImportBatchStatus::Prepared);
});

function validationProcess(string $command, User $actor, ImportBatch $batch, string|int $argument, string $signal): Process
{
    return new Process([
        PHP_BINARY, base_path('tests/Fixtures/validate-import-batch.php'), $command, (string) $batch->organization_id,
        (string) $batch->id, (string) $argument, (string) $actor->id, $signal,
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test', 'DB_URL' => ''], timeout: 20);
}

function waitForValidationSignal(Process $worker, string $signal): void
{
    $deadline = microtime(true) + 8;
    while (! file_exists($signal) && $worker->isRunning() && microtime(true) < $deadline) {
        usleep(25000);
        clearstatcache();
    }
    expect(file_exists($signal))->toBeTrue($worker->getErrorOutput());
}

it('fences overlapping PostgreSQL workers and converges after interruption or cancellation', function (string $boundary): void {
    [$owner, $batch] = validationFixture("date,amount,currency,id\n2024-01-03,12.3400,USD\n2024-01-04,3,USD\n2024-01-05,2,USD\n");
    $old = submitImportValidation($owner, $batch);
    $disk = Storage::disk('ingestion');
    $disk->makeDirectory('validation-fixture');
    $signal = $disk->path('validation-fixture/ready');
    $worker = validationProcess('work', $owner, $batch, $old->revision, $signal);
    $worker->start();
    try {
        waitForValidationSignal($worker, $signal);
        expect(ImportValidationError::query()->where('import_validation_id', $old->id)->count())->toBe(1)
            ->and($old->refresh()->summary)->toBeNull();
        runFixtureValidation($old);
        expect($batch->refresh()->parse_attempts)->toBe(1)
            ->and($old->refresh()->status)->toBe(ValidationStatus::Pending);
        if ($boundary === 'cancel') {
            asImportMember($owner, $batch, fn () => app(ManageImportBatchLifecycle::class)->cancel($owner, $batch->id));
            touch($signal.'.release');
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
            expect($old->refresh()->status)->toBe(ValidationStatus::Cancelled)
                ->and($batch->refresh()->status)->toBe(ImportBatchStatus::Cancelled)
                ->and(ImportValidationError::query()->count())->toBe(0);
            asImportMember($owner, $batch, fn () => app(ManageImportBatchLifecycle::class)->retry($owner, $batch->id));
            $current = ImportValidation::query()->findOrFail($batch->refresh()->current_validation_id);
            expect($current->id)->not->toBe($old->id)->and($current->effective_settings)->toBe($old->effective_settings);
            runFixtureValidation($old);
            expect($current->refresh()->status)->toBe(ValidationStatus::Pending);
        } else {
            if ($boundary === 'terminate') {
                $worker->stop(0, 9);
            }
            DB::table('import_batches')->where('id', $batch->id)
                ->update(['parse_lease_until' => now()->subSecond(), 'parse_due_at' => now()->subSecond()]);
            $current = $old;
        }
        runFixtureValidation($current);
        if ($boundary === 'expire') {
            touch($signal.'.release');
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
        }
        expect($current->refresh()->status)->toBe(ValidationStatus::Passed)
            ->and($current->summary)->toMatchArray(['inspected' => 3, 'valid' => 3, 'warnings' => 3, 'retained_rows' => 3])
            ->and(ImportValidationError::query()->count())->toBe(3)
            ->and(validationAuditCount(AuditAction::ImportValidationCompleted, $current->id))->toBe(1)
            ->and($batch->refresh()->status)->toBe(ImportBatchStatus::Ready);
    } finally {
        $worker->stop(0, 9);
        $disk->deleteDirectory('validation-fixture');
    }
})->with(['process interruption' => ['terminate'], 'expired claim' => ['expire'], 'cancellation and explicit retry' => ['cancel']]);

it('serializes independent concurrent submissions and confirmations with one audit each', function (): void {
    [$owner, $batch] = validationFixture();
    $disk = Storage::disk('ingestion');
    $disk->makeDirectory('validation-fixture');
    $race = function (string $command, string|int $argument) use ($owner, $batch, $disk): array {
        $workers = [];
        DB::beginTransaction();
        try {
            DB::table('organizations')->where('id', $batch->organization_id)->lockForUpdate()->first();
            for ($i = 1; $i <= 2; $i++) {
                $signal = $disk->path('validation-fixture/'.$command.$i);
                $worker = validationProcess($command, $owner, $batch, $argument, $signal);
                $worker->start();
                $workers[] = $worker;
                waitForValidationSignal($worker, $signal);
            }
        } finally {
            DB::rollBack();
            foreach ($workers as $worker) {
                $worker->wait();
            }
        }

        return array_map(static function (Process $worker): int {
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());

            return (int) trim($worker->getOutput());
        }, $workers);
    };
    [$first, $duplicate] = $race('submit', (string) Str::uuid());
    expect($duplicate)->toBe($first)->and($batch->validations()->count())->toBe(1)
        ->and(validationAuditCount(AuditAction::ImportValidationStarted, $first))->toBe(1);
    $validation = $batch->validations()->findOrFail($first);
    runFixtureValidation($validation);
    expect($race('confirm', $first))->toBe([$batch->id, $batch->id])
        ->and($batch->refresh()->status)->toBe(ImportBatchStatus::Prepared)
        ->and(validationAuditCount(AuditAction::ImportBatchPrepared, $batch->id))->toBe(1);
    $template = asImportMember($owner, $batch, fn () => app(ManageMappingTemplates::class)->create($owner, $batch->data_source_id, 'Ledger layout'));
    [$left, $right] = $race('publish', $template->id);
    expect($left)->not->toBe($right)
        ->and($template->versions()->orderBy('version_number')->pluck('version_number')->all())->toBe([1, 2])
        ->and(validationAuditCount(AuditAction::MappingVersionCreated, $left))->toBe(1)
        ->and(validationAuditCount(AuditAction::MappingVersionCreated, $right))->toBe(1);
});

it('rejects a confirmation waiting on the organization lock when a new validation becomes current', function (): void {
    [$owner, $batch] = validationFixture();
    $first = submitImportValidation($owner, $batch);
    runFixtureValidation($first);
    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Ready);

    $disk = Storage::disk('ingestion');
    $disk->makeDirectory('validation-fixture');
    $signal = $disk->path('validation-fixture/waiting-confirmation');
    $confirmation = validationProcess('confirm', $owner, $batch, $first->id, $signal);
    try {
        $fresh = DB::transaction(function () use ($owner, $batch, $confirmation, $signal): ImportValidation {
            DB::table('organizations')->where('id', $batch->organization_id)->lockForUpdate()->first();
            $confirmation->start();
            waitForValidationSignal($confirmation, $signal);

            return submitImportValidation($owner, $batch);
        });
        expect($confirmation->wait())->toBe(3)
            ->and($confirmation->getErrorOutput())->toContain('The selected validation is no longer current.')
            ->and($batch->refresh()->current_validation_id)->toBe($fresh->id)
            ->and($first->refresh()->status)->toBe(ValidationStatus::Passed)
            ->and(validationAuditCount(AuditAction::ImportBatchPrepared, $batch->id))->toBe(0);
        runFixtureValidation($fresh);
        expect(confirmFixtureValidation($owner, $batch, $fresh->id)->status)->toBe(ImportBatchStatus::Prepared);
    } finally {
        $confirmation->stop(0);
    }
});

it('bounds failed diagnostic writes and creates a fresh revision on explicit retry', function (): void {
    [$owner, $batch] = validationFixture("date,amount,currency,id\n2024-01-03,12.3400,USD\n2024-01-04,3,USD\n");
    config(['ingestion.validation.chunk_rows' => 1]);
    $first = submitImportValidation($owner, $batch);
    $firstRow = ImportRow::query()->where('import_batch_id', $batch->id)->min('id');
    DB::statement('ALTER TABLE import_validation_errors ADD CONSTRAINT staged_warning_fault CHECK (import_row_id <= '.(int) $firstRow.')');
    try {
        runFixtureValidation($first);
        expect($first->refresh()->status)->toBe(ValidationStatus::Pending)
            ->and(ImportValidationError::query()->count())->toBe(1);
        runFixtureValidation($first);
        runFixtureValidation($first);
        expect($first->refresh()->status)->toBe(ValidationStatus::Failed)
            ->and($batch->refresh()->status)->toBe(ImportBatchStatus::Failed)
            ->and(ImportValidationError::query()->count())->toBe(0)
            ->and(validationAuditCount(AuditAction::ImportValidationFailed, $first->id))->toBe(1);
    } finally {
        DB::statement('ALTER TABLE import_validation_errors DROP CONSTRAINT staged_warning_fault');
    }

    asImportMember($owner, $batch, fn () => app(ManageImportBatchLifecycle::class)->retry($owner, $batch->id));
    $second = $batch->validations()->findOrFail($batch->refresh()->current_validation_id);
    runFixtureValidation($second);
    expect($second->refresh()->status)->toBe(ValidationStatus::Passed)
        ->and($first->refresh()->status)->toBe(ValidationStatus::Failed);
});
