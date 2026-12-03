<?php

declare(strict_types=1);

// Run from the repository root against a dedicated, migrated local PostgreSQL database.
use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\ConfirmImport;
use App\Modules\Ingestion\Actions\RunImportParse;
use App\Modules\Ingestion\Actions\RunImportValidation;
use App\Modules\Ingestion\Actions\StartImportParsing;
use App\Modules\Ingestion\Actions\StartImportValidation;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Parsing\ParseLimits;
use App\Modules\Tenancy\Actions\CreateOrganization;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Ingestion\Workbook;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$root = (string) config('filesystems.disks.ingestion.root');
if ($app->configurationIsCached() || ! $app->environment('local') || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'reconciliation_phase26'
    || config('database.connections.pgsql.url') || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('ingestion.disk') !== 'ingestion' || ! str_starts_with($root, '/tmp/reconciliation-phase26/')) {
    fwrite(STDERR, "An isolated PostgreSQL database and Phase 2.6 temporary storage are required.\n");
    exit(2);
}

[$format, $rows, $columns, $shape] = array_pad(array_slice($argv, 1), 4, null);
$rows = (int) $rows;
$columns = (int) $columns;
$limits = ParseLimits::configured();
if (! in_array($format, ['csv', 'xlsx'], true) || ! in_array($shape, ['clean', 'few-invalid', 'invalid-heavy', 'over-limit'], true)
    || $rows < 1 || $rows > min(100000, $limits->records) || $columns < 5 || $columns > min(100, $limits->columns)
    || ($shape === 'over-limit' ? $rows !== $limits->records : $rows >= $limits->records)) {
    fwrite(STDERR, "Usage: benchmark.php csv|xlsx data_rows columns clean|few-invalid|invalid-heavy|over-limit\n");
    exit(2);
}

$stream = tmpfile();
if ($stream === false) {
    throw new RuntimeException('Cannot open the fixture file.');
}
$header = ['date', 'amount', 'currency', 'id', 'description'];
for ($column = 6; $column <= $columns; $column++) {
    $header[] = 'field_'.$column;
}
$writeRow = static function (array $values, bool $number = false) use ($stream, $format): void {
    if ($format === 'csv') {
        fputcsv($stream, $values, ',', '"', '');

        return;
    }
    fwrite($stream, '<row>');
    foreach ($values as $column => $value) {
        fwrite($stream, $number && $column === 1
            ? '<c><v>'.$value.'</v></c>' : '<c t="inlineStr"><is><t>'.$value.'</t></is></c>');
    }
    fwrite($stream, '</row>');
};
if ($format === 'xlsx') {
    fwrite($stream, '<worksheet xmlns="'.Workbook::NS.'"><sheetData>');
}
$writeRow($header);
$expectedInvalid = 0;
for ($row = 1; $row <= $rows; $row++) {
    $bad = ($shape === 'invalid-heavy' && $row % 2 === 1) || ($shape === 'few-invalid' && ($row + 1) % 10000 === 0);
    $expectedInvalid += (int) $bad;
    $values = [sprintf('2024-06-%02d 12:34:56', 1 + $row % 28), $bad ? 'bad' : ($row % 997).'.05000000',
        'USD', sprintf('%012d', $row), 'synthetic entry '.$row];
    for ($column = 6; $column <= $columns; $column++) {
        $values[] = 'field_'.$column.'_'.($row % 101);
    }
    $writeRow($values, ! $bad);
}
if ($format === 'xlsx') {
    fwrite($stream, '</sheetData></worksheet>');
    fflush($stream);
    $archive = Workbook::create(files: ['xl/worksheets/sheet1.xml' => stream_get_meta_data($stream)['uri']]);
    fclose($stream);
    $stream = $archive;
}
fflush($stream);

$relationBytes = static fn (): int => (int) DB::scalar(<<<'SQL'
    SELECT sum(pg_total_relation_size(oid)) FROM pg_class
    WHERE relname IN ('import_batches','import_rows','import_validations','import_validation_errors','audit_events')
      AND relnamespace = 'public'::regnamespace
    SQL);
$context = app(TenantContext::class);
$owner = User::factory()->create();
$organization = app(CreateOrganization::class)->execute($owner, 'Phase 2.6 capacity '.$owner->id);
$source = DataSource::factory()->for($organization)->create(['timezone' => 'America/New_York']);
$initialDbBytes = $relationBytes();
memory_reset_peak_usage();
$started = hrtime(true);
$batch = app(UploadImportBatch::class)->execute($owner, $organization->id, $source->id,
    new UploadedFile(stream_get_meta_data($stream)['uri'], 'synthetic.'.$format, test: true))->batch;
$uploadSeconds = (hrtime(true) - $started) / 1e9;
fclose($stream);
$profile = ['header' => 1] + ($format === 'csv' ? ['delimiter' => ','] : ['worksheet' => 'Ledger']);
$context->runForMember($owner, $organization->id, fn () => app(StartImportParsing::class)->execute($owner, $batch->id, $profile));
$batch->refresh();
$parse = $context->runForOrganization($organization->id, fn () => app(RunImportParse::class)->execute($batch->id, $batch->processing_revision));
$batch->refresh();
$validation = null;
$confirmSeconds = null;
$expected = $shape === 'over-limit' && $batch->failure_code === ParsingFailure::Limit && $batch->published_revision === null;
if ($batch->status === ImportBatchStatus::AwaitingMapping && $parse['records'] === $rows && $shape !== 'over-limit') {
    $revision = $context->runForMember($owner, $organization->id, fn () => app(StartImportValidation::class)->execute($owner, $batch->id, (string) Str::uuid(), inlineMapping: [
        'bindings' => ['transaction_date' => 1, 'amount' => 2, 'currency' => 3, 'external_id' => 4, 'description' => 5],
        'settings' => ['date_format' => 'Y-m-d H:i:s', 'timezone' => 'source', 'amount_mode' => 'signed',
            'positive_direction' => 'credit', 'stable_external_id' => true],
    ]));
    $validation = $context->runForOrganization($organization->id, fn () => app(RunImportValidation::class)->execute($batch->id, $revision->revision));
    $revision->refresh();
    $expected = $revision->status === ($expectedInvalid === 0 ? ValidationStatus::Passed : ValidationStatus::Invalid)
        && $revision->summary['inspected'] === $rows && $revision->summary['invalid'] === $expectedInvalid;
    if ($expected && $expectedInvalid === 0) {
        $confirmStart = hrtime(true);
        $prepared = $context->runForMember($owner, $organization->id, fn () => app(ConfirmImport::class)->execute($owner, $batch->id, $revision->id));
        $confirmSeconds = (hrtime(true) - $confirmStart) / 1e9;
        $expected = $prepared->status === ImportBatchStatus::Prepared;
    }
}
$batch->refresh();
$endToEnd = (hrtime(true) - $started) / 1e9;
echo json_encode([
    'format' => $format, 'rows' => $rows, 'columns' => $columns, 'shape' => $shape,
    'organization' => $organization->id, 'batch' => $batch->id, 'status' => $batch->status->value,
    'failure' => $batch->failure_code?->value, 'expected_outcome' => $expected,
    'upload_seconds' => $uploadSeconds, 'parse' => $parse, 'validation' => $validation,
    'confirmation_seconds' => $confirmSeconds, 'end_to_end_seconds' => $endToEnd,
    'rows_per_second' => $parse === null ? null : $rows / $endToEnd,
    'php_peak_bytes' => memory_get_peak_usage(true), 'database_growth_bytes' => $relationBytes() - $initialDbBytes,
    'original_storage_bytes' => $batch->file_size,
], JSON_THROW_ON_ERROR).PHP_EOL;
exit($expected ? 0 : 1);
