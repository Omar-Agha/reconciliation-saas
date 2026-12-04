<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\ConfirmImport;
use App\Modules\Ingestion\Actions\ManageMappingTemplates;
use App\Modules\Ingestion\Actions\StartImportValidation;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ValidationFailure;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Jobs\ValidateImportBatch;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Ingestion\Validation\FinancialRowEvaluator;
use App\Modules\Ingestion\Validation\FinancialRowValidator;
use App\Modules\Ingestion\Validation\ImportValidationException;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\PreparedCivilDate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fixtures\Ingestion\PublishedImport;

final class AlternateFinancialReplayEvaluator implements FinancialRowEvaluator
{
    private FinancialRowValidator $versionOne;

    public function __construct(array $bindings, array $settings)
    {
        $this->versionOne = new FinancialRowValidator($bindings, $settings);
    }

    public function interpret(array $cells, bool $isRepeatedId = false): array
    {
        $result = $this->versionOne->interpret($cells, $isRepeatedId);
        if (($result['values']['amount'] ?? null) === '12.0300') {
            $result['issues'][] = ['code' => 'row.invalid_amount', 'severity' => 'error', 'field' => 'amount', 'column' => 2];
            $result['errors']++;
        } elseif (isset($result['values']['amount'])) {
            $result['values']['amount'] = '777.0700';
        }

        return $result;
    }
}

function switchReplayEvaluator(): void
{
    app()->instance(FinancialEvaluators::class, new FinancialEvaluators(2, [
        1 => FinancialRowValidator::class, 2 => AlternateFinancialReplayEvaluator::class,
    ]));
}

function submitReplayValidation(User $actor, ImportBatch $batch, ?int $mappingVersion = null): ImportValidation
{
    return app(TenantContext::class)->runForMember($actor, $batch->organization_id,
        fn () => app(StartImportValidation::class)->execute($actor, $batch->id, (string) Str::uuid(), $mappingVersion, $mappingVersion === null ? [
            'bindings' => ['transaction_date' => 1, 'amount' => 2, 'currency' => 3],
            'settings' => ['date_format' => 'Y-m-d', 'amount_mode' => 'signed', 'positive_direction' => 'credit'],
        ] : null));
}

function runReplayValidation(ImportValidation $validation): void
{
    Bus::dispatchSync(new ValidateImportBatch($validation->organization_id, $validation->import_batch_id, $validation->revision));
}

function prepareReplayImport(User $actor, ImportValidation $validation): ImportBatch
{
    return app(TenantContext::class)->runForMember($actor, $validation->organization_id,
        fn () => app(ConfirmImport::class)->execute($actor, $validation->import_batch_id, $validation->id));
}

function preparedReplayPage(User $actor, ImportBatch $batch, int $after = 0, int $limit = 64): array
{
    return app(TenantContext::class)->runForMember($actor, $batch->organization_id,
        fn () => app(PreparedImportQuery::class)->page($actor, $batch->id, $after, $limit));
}

beforeEach(fn () => Storage::fake('ingestion'));

it('reads a historical Prepared validation with exact provenance across version, source and timezone changes', function (): void {
    $actor = User::factory()->create();
    $organization = createTestOrganization($actor);
    $source = DataSource::factory()->for($organization)->create(['default_currency' => 'USD', 'timezone' => 'America/New_York']);
    $batch = PublishedImport::create($actor, $source, "local,amount,id,optional\n2024-03-10 03:30:00,9007199254740993.0500,000047\n\n2024-11-03 03:00:00,-0.000,000048,\n");
    $templates = app(ManageMappingTemplates::class);
    [$template, $version] = app(TenantContext::class)->runForMember($actor, $organization->id, function () use ($actor, $batch, $source, $templates): array {
        $template = $templates->create($actor, $source->id, 'Versioned import');

        return [$template, $templates->publishVersion($actor, $source->id, $template->id, $batch->id, [
            'bindings' => ['transaction_date' => 1, 'amount' => 2, 'external_id' => 3, 'description' => 4],
            'settings' => ['date_format' => 'Y-m-d H:i:s', 'timezone' => 'source', 'currency' => 'source', 'amount_mode' => 'signed',
                'positive_direction' => 'credit', 'stable_external_id' => true],
        ])];
    });
    expect(fn () => preparedReplayPage($actor, $batch))->toThrow(ImportValidationException::class, 'validation_contract');
    $validation = submitReplayValidation($actor, $batch, $version->id);
    runReplayValidation($validation);
    $batch = prepareReplayImport($actor, $validation);
    $first = preparedReplayPage($actor, $batch, limit: 1);
    expect($first['next_position'])->toBe(2)
        ->and($first['evidence'])->toMatchArray(['organization_id' => $organization->id, 'data_source_id' => $source->id,
            'import_batch_id' => $batch->id, 'parsing_revision' => $batch->published_revision, 'validation_id' => $validation->id,
            'validation_revision' => $validation->revision, 'validator_version' => 1, 'mapping_version_id' => $version->id,
            'confirmed_by_user_id' => $actor->id, 'confirmed_at' => $batch->confirmed_at, 'row_count' => 2])
        ->and($first['evidence']['original']['sha256'])->toBe($batch->file_sha256)
        ->and($first['evidence']['original']['byte_count'])->toBe($batch->file_size)
        ->and($first['evidence']['mapping'])->toBe($version->refresh()->configuration)
        ->and($first['evidence']['effective_settings'])->toBe($validation->refresh()->effective_settings)
        ->and($first['rows'][0]['values'])->toEqual(['transaction_date' => ['kind' => 'timestamp', 'value' => '2024-03-10T07:30:00Z', 'offset_seconds' => -14400],
            'amount' => '9007199254740993.0500', 'direction' => 'credit', 'external_id' => '000047', 'currency' => 'USD'])
        ->and($first['rows'][0]['issues'])->toBe([['code' => 'row.width_mismatch', 'severity' => 'warning', 'field' => null, 'column' => null]]);
    $second = preparedReplayPage($actor, $batch, after: 2, limit: 1);
    expect($second['next_position'])->toBeNull()
        ->and($second['rows'][0]['source_position'])->toBe(4)
        ->and($second['rows'][0]['id'])->not->toBe($first['rows'][0]['id'])
        ->and($second['rows'][0]['values'])->toEqual(['transaction_date' => ['kind' => 'timestamp', 'value' => '2024-11-03T08:00:00Z', 'offset_seconds' => -18000],
            'amount' => '-0.000', 'external_id' => '000048', 'currency' => 'USD']);

    switchReplayEvaluator();
    $source->forceFill(['default_currency' => 'EUR', 'timezone' => 'Asia/Damascus'])->save();
    app(TenantContext::class)->runForMember($actor, $organization->id, fn () => $templates->archive($actor, $source->id, $template->id));
    $previousTimezone = date_default_timezone_get();
    try {
        date_default_timezone_set('Pacific/Auckland');
        expect(preparedReplayPage($actor, $batch, limit: 1))->toEqual($first)
            ->and(preparedReplayPage($actor, $batch, after: 2, limit: 1))->toEqual($second);
    } finally {
        date_default_timezone_set($previousTimezone);
    }
    $analyst = User::factory()->create();
    addTestMember($organization, $analyst, OrganizationRole::Analyst);
    $foreign = User::factory()->create();
    $other = createTestOrganization($foreign);
    expect(fn () => preparedReplayPage($analyst, $batch))->toThrow(AuthorizationException::class)
        ->and(fn () => app(TenantContext::class)->runForMember($foreign, $other->id,
            fn () => app(PreparedImportQuery::class)->page($foreign, $batch->id)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => preparedReplayPage($actor, $batch, limit: 129))->toThrow(InvalidArgumentException::class);
});

it('pins the current evaluator only for a new request and fails closed when a pinned version is absent', function (): void {
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create();
    switchReplayEvaluator();
    $batch = PublishedImport::create($owner, $source, "date,amount,currency\n2024-01-01,11.00,USD\n");
    $validation = submitReplayValidation($owner, $batch);
    expect($validation->validator_version)->toBe(2);
    runReplayValidation($validation);
    $prepared = prepareReplayImport($owner, $validation);
    expect(preparedReplayPage($owner, $prepared)['rows'][0]['values']['amount'])->toBe('777.0700');
    $other = PublishedImport::create($owner, $source, "date,amount,currency\n2024-01-02,11.00,USD\n");
    $pending = submitReplayValidation($owner, $other);
    $preparedBefore = $prepared->refresh()->getRawOriginal();
    $validationBefore = $validation->refresh()->getRawOriginal();

    app()->instance(FinancialEvaluators::class, new FinancialEvaluators);
    expect(fn () => preparedReplayPage($owner, $prepared))->toThrow(ImportValidationException::class, 'validation_contract');
    runReplayValidation($pending);
    expect($pending->refresh()->status)->toBe(ValidationStatus::Failed)
        ->and($other->refresh()->failure_code)->toBe(ValidationFailure::Contract)
        ->and($prepared->refresh()->getRawOriginal())->toBe($preparedBefore)
        ->and($validation->refresh()->getRawOriginal())->toBe($validationBefore);
});

it('uses the original evaluator and exact revision on automatic retry after the current version changes', function (): void {
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create();
    $batch = PublishedImport::create($owner, $source, "date,amount,currency,unused\n2024-01-01,12.0300,USD\n");
    $validation = submitReplayValidation($owner, $batch);
    DB::statement('ALTER TABLE import_validation_errors ADD CONSTRAINT phase261_retry_fixture CHECK (false)');
    try {
        runReplayValidation($validation);
    } finally {
        DB::statement('ALTER TABLE import_validation_errors DROP CONSTRAINT phase261_retry_fixture');
    }
    expect($validation->refresh()->status)->toBe(ValidationStatus::Pending)
        ->and($batch->refresh()->parse_attempts)->toBe(1);
    switchReplayEvaluator();
    $this->travel(31)->seconds();
    runReplayValidation($validation);
    expect($validation->refresh()->status)->toBe(ValidationStatus::Passed)
        ->and($validation->validator_version)->toBe(1)
        ->and($batch->refresh()->current_validation_id)->toBe($validation->id)
        ->and($batch->parse_attempts)->toBe(2);
});

it('rejects an otherwise successful revision with inconsistent published totals', function (): void {
    $owner = User::factory()->create();
    $source = DataSource::factory()->for(createTestOrganization($owner))->create();
    $batch = PublishedImport::create($owner, $source, "date,amount,currency\n2024-01-01,1,USD\n2024-01-02,2,USD\n");
    $validation = submitReplayValidation($owner, $batch);
    DB::transaction(function () use ($batch, $validation): void {
        $validation->status = ValidationStatus::Passed;
        $validation->completed_at = now()->toImmutable();
        $validation->summary = ['inspected' => 1, 'valid' => 1, 'invalid' => 0, 'blocking_errors' => 0, 'warnings' => 0,
            'retained_rows' => 0, 'details_truncated' => false, 'batch_code' => null];
        $validation->save();
        $batch->refresh();
        $batch->status = ImportBatchStatus::Ready;
        $batch->clearParsingLease();
        $batch->save();
    });
    $prepared = prepareReplayImport($owner, $validation);
    expect(fn () => preparedReplayPage($owner, $prepared))->toThrow(ImportValidationException::class, 'validation_contract');
});

it('resolves Money from a Prepared timestamp using its historical civil date', function (): void {
    $actor = User::factory()->create();
    $organization = createTestOrganization($actor);
    $source = DataSource::factory()->for($organization)->create();
    $batch = PublishedImport::create($actor, $source, "datetime,amount,currency\n2026-09-17T00:15:00+05:30,-000150.2500,USD\n");

    $validation = app(TenantContext::class)->runForMember($actor, $organization->id,
        fn () => app(StartImportValidation::class)->execute($actor, $batch->id, (string) Str::uuid(), null, [
            'bindings' => ['transaction_date' => 1, 'amount' => 2, 'currency' => 3],
            'settings' => ['date_format' => 'Y-m-d\TH:i:sP', 'amount_mode' => 'signed', 'positive_direction' => 'credit'],
        ]));
    runReplayValidation($validation);
    $prepared = prepareReplayImport($actor, $validation);

    $values = preparedReplayPage($actor, $prepared)['rows'][0]['values'];
    $civilDate = PreparedCivilDate::fromEvaluated($values['transaction_date']);
    $currency = (new CurrencyCatalog)->resolve(1, $values['currency'], $civilDate);

    expect($values['transaction_date'])->toBe(['kind' => 'timestamp', 'value' => '2026-09-16T18:45:00Z', 'offset_seconds' => 19800])
        ->and($civilDate)->toBe('2026-09-17')
        ->and($values['amount'])->toBe('-000150.2500')
        ->and($values['direction'])->toBe('debit')
        ->and(Money::fromDecimal($values['amount'], $currency)->minorUnits())->toBe(-15025);
});
