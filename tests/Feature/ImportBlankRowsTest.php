<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\StartImportParsing;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Jobs\ParseImportBatch;
use App\Modules\Ingestion\Mapping\ColumnMapping;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Parsing\ParserProfile;
use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Actions\RegisterTransactionSourceContract;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Fixtures\Ingestion\Workbook;
use Tests\Fixtures\Transactions\ExecutionFixture as Execution;
use Tests\Fixtures\Transactions\PersistenceFixture;

beforeEach(function (): void {
    Storage::fake('ingestion');
    Bus::fake([NormalizePreparedImport::class]);
});

function parseBlankRowFixture(User $actor, DataSource $source, UploadedFile $file, array $profile, bool $legacy = false): ImportBatch
{
    $batch = app(UploadImportBatch::class)->execute($actor, $source->organization_id, $source->id, $file)->batch;
    $batch = app(TenantContext::class)->runForMember($actor, $batch->organization_id,
        fn () => app(StartImportParsing::class)->execute($actor, $batch->id, $profile));
    if ($legacy) {
        // Simulate a durable v1 request admitted before deploying the v2 worker.
        DB::table('import_batches')->where('id', $batch->id)->update(['parser_version' => ParserProfile::LEGACY_VERSION]);
    }
    dispatch_sync(new ParseImportBatch($batch->organization_id, $batch->id, $batch->processing_revision));

    return $batch->refresh();
}

it('keeps the affected legacy workbook frozen and normalizes four rows from an isolated fresh upload', function (): void {
    $actor = User::factory()->create();
    $org = createTestOrganization($actor);
    $oldSource = DataSource::factory()->for($org)->create();
    $newSource = DataSource::factory()->for($org)->create();
    $rows = Workbook::HEADER;
    for ($i = 2; $i <= 5; $i++) {
        $rows .= '<row r="'.$i.'"><c r="A'.$i.'" t="inlineStr"><is><t>2026-12-05</t></is></c><c r="B'.$i.'"><v>15.01</v></c>'
            .'<c r="C'.$i.'" t="inlineStr"><is><t>USD</t></is></c><c r="D'.$i.'" t="inlineStr"><is><t>PAY-00'.$i.'</t></is></c></row>';
    }
    $rows .= '<row r="6" spans="1:4" ht="14" customHeight="1"><c r="A6" s="1"/><c r="B6" s="1"/><c r="C6" s="1"/><c r="D6" s="1"/></row>';
    $sheet = str_replace('<sheetData>', '<dimension ref="A1:D6"/><sheetData>', Workbook::sheet($rows));
    $workbook = Workbook::create(overrides: ['xl/worksheets/sheet1.xml' => $sheet]);
    $bytes = stream_get_contents($workbook);
    fclose($workbook);
    $file = fn () => UploadedFile::fake()->createWithContent('formatted-tail.xlsx', $bytes);
    $options = ['header' => 1, 'worksheet' => 'Ledger'];
    $old = parseBlankRowFixture($actor, $oldSource, $file(), $options, legacy: true);
    $invalid = (new PersistenceFixture($actor, $oldSource))->validate($old, false);

    expect($old->parser_version)->toBe(1)
        ->and($old->parser_metadata['record_count'])->toBe(5)
        ->and($old->parser_metadata)->not->toHaveKey('data_records_scanned')
        ->and($invalid->status)->toBe(ValidationStatus::Invalid)
        ->and($invalid->summary['invalid'])->toBe(1);
    $original = $old->refresh()->getRawOriginal();
    $validation = $invalid->getRawOriginal();
    $oldRows = ImportRow::query()->published($org->id, $old->id)->orderBy('source_position')->get()->map->getRawOriginal()->all();

    $duplicate = app(UploadImportBatch::class)->execute($actor, $org->id, $oldSource->id, $file());
    expect($duplicate->created)->toBeFalse()->and($duplicate->batch->id)->toBe($old->id);
    $tenant = app(TenantContext::class);
    expect(fn () => $tenant->runForMember($actor, $org->id, fn () => app(StartImportParsing::class)->execute($actor, $old->id, $options)))
        ->toThrow(ValidationException::class);
    expect(fn () => DB::transaction(fn () => DB::table('import_batches')->where('id', $old->id)->update([
        'published_revision' => $old->published_revision + 1,
    ])))->toThrow(QueryException::class, 'Published import structure is immutable');

    $new = parseBlankRowFixture($actor, $newSource, $file(), $options);
    $fixture = new PersistenceFixture($actor, $newSource);
    $passed = $fixture->validate($new, false);
    $new = $fixture->confirm($new, $passed);
    $tenant->runForMember($actor, $org->id, fn () => app(RegisterTransactionSourceContract::class)
        ->execute($actor, $newSource->id, TransactionIdentityMode::RowOnly));
    $run = Execution::start($new, $actor);
    Execution::deliver($org->id, $run->id);
    $result = Execution::execution($run->id);

    expect($new->parser_version)->toBe(2)
        ->and($new->parser_metadata['data_records_scanned'])->toBe(5)
        ->and($new->parser_metadata['blank_position_sample'])->toBe([6])
        ->and(ImportRow::query()->published($org->id, $new->id)->orderBy('source_position')->pluck('source_position')->all())->toBe([2, 3, 4, 5])
        ->and($passed->summary['valid'])->toBe(4)
        ->and($passed->summary['blocking_errors'])->toBe(0)
        ->and($result->status)->toBe(NormalizationStatus::Completed)
        ->and($result->materialized_count)->toBe(4)
        ->and($new->file_sha256)->toBe(hash('sha256', $bytes))
        ->and(Storage::disk('ingestion')->get($old->object_key))->toBe($bytes)
        ->and(Storage::disk('ingestion')->get($new->object_key))->toBe($bytes)
        ->and($old->refresh()->getRawOriginal())->toBe($original)
        ->and($invalid->refresh()->getRawOriginal())->toBe($validation)
        ->and(ImportRow::query()->published($org->id, $old->id)->orderBy('source_position')->get()->map->getRawOriginal()->all())->toBe($oldRows);
});

it('preserves actual v1 Prepared replay and layout compatibility across v2 parses', function (): void {
    $actor = User::factory()->create();
    $org = createTestOrganization($actor);
    $source = DataSource::factory()->for($org)->create();
    $profile = ['header' => 1, 'delimiter' => ','];
    $file = fn (string $rows) => UploadedFile::fake()->createWithContent('ledger.csv', "date,amount,currency,external\n".$rows);
    $old = parseBlankRowFixture($actor, $source, $file("2026-12-05,-0,USD,0001\n"), $profile, legacy: true);
    $fixture = new PersistenceFixture($actor, $source);
    $old = $fixture->confirm($old, $fixture->validate($old, false));
    $replay = fn () => app(TenantContext::class)->runForMember($actor, $org->id,
        fn () => app(PreparedImportQuery::class)->page($actor, $old->id));
    $historical = $replay();
    $new = parseBlankRowFixture($actor, $source, $file("2026-12-05,1,USD,0002\n,,,\n"), $profile);
    expect($old->refresh()->status)->toBe(ImportBatchStatus::Prepared)
        ->and($historical['evidence']['parser_version'])->toBe(1)
        ->and($replay())->toEqual($historical)
        ->and($new->parser_metadata['record_count'])->toBe(1)
        ->and(ColumnMapping::structureSignature($new))->toBe(ColumnMapping::structureSignature($old));
});
