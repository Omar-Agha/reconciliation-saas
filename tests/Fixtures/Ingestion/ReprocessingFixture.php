<?php

declare(strict_types=1);

namespace Tests\Fixtures\Ingestion;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\ManageImportReprocessing;
use App\Modules\Ingestion\Actions\RunImportParse;
use App\Modules\Ingestion\Actions\StartImportParsing;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use App\Modules\Ingestion\Enums\ReprocessingReason;
use App\Modules\Ingestion\Jobs\ParseImportBatch;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Tenancy\Actions\CreateOrganization;
use App\Modules\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

final readonly class ReprocessingFixture
{
    public function __construct(public User $actor, public DataSource $source, public ImportBatch $batch, public string $bytes) {}

    public static function create(bool $workbook = true, bool $widerBlank = false): self
    {
        $actor = User::factory()->create();
        $source = DataSource::factory()->for(app(CreateOrganization::class)->execute($actor, 'Reprocessing test'))->create();
        $bytes = $workbook ? self::formattedWorkbook($widerBlank) : "date,amount,currency,external\n2026-12-05,1.00,USD,CSV-1\n2026-12-05,2.00,USD,CSV-2\n";
        $file = UploadedFile::fake()->createWithContent($workbook ? 'formatted-tail.xlsx' : 'ledger.csv', $bytes);
        $batch = app(UploadImportBatch::class)->execute($actor, $source->organization_id, $source->id, $file)->batch;
        $options = $workbook ? ['header' => 1, 'worksheet' => 'Ledger'] : ['header' => 1, 'delimiter' => ','];
        $batch = app(TenantContext::class)->runForMember($actor, $source->organization_id,
            fn () => app(StartImportParsing::class)->execute($actor, $batch->id, $options));
        DB::table('import_batches')->where('id', $batch->id)->update(['parser_version' => 1]);
        self::deliver($batch);

        return new self($actor, $source, $batch->refresh(), $bytes);
    }

    public function asMember(Closure $operation, ?User $actor = null): mixed
    {
        return app(TenantContext::class)->runForMember($actor ?? $this->actor, $this->source->organization_id, $operation);
    }

    public function admit(string $id, ?User $actor = null): ImportBatch
    {
        return $this->asMember(fn () => app(ManageImportReprocessing::class)->start(
            $actor ?? $this->actor, $this->source->id, $this->batch->id, $this->batch->published_revision,
            $this->batch->processing_revision, $id, ReprocessingReason::EmptyRowPolicy, true,
        ), $actor);
    }

    public static function deliver(ImportBatch $batch, ?int $revision = null): void
    {
        $job = new ParseImportBatch($batch->organization_id, $batch->id, $revision ?? $batch->processing_revision);
        $job->middleware()[0]->handle($job, fn () => $job->handle(app(RunImportParse::class)));
    }

    private static function formattedWorkbook(bool $widerBlank): string
    {
        $rows = Workbook::HEADER;
        for ($position = 2; $position <= 5; $position++) {
            $rows .= '<row r="'.$position.'"><c r="A'.$position.'" t="inlineStr"><is><t>2026-12-05</t></is></c>'
                .'<c r="B'.$position.'"><v>15.01</v></c><c r="C'.$position.'" t="inlineStr"><is><t>USD</t></is></c>'
                .'<c r="D'.$position.'" t="inlineStr"><is><t>PAY-00'.$position.'</t></is></c></row>';
        }
        $rows .= '<row r="6" spans="1:4" ht="14" customHeight="1"><c r="A6" s="1"/><c r="B6" s="1"/><c r="C6" s="1"/><c r="D6" s="1"/></row>';
        $dimension = 'A1:D6';
        if ($widerBlank) {
            $rows = str_replace('<c r="D6" s="1"/>', '<c r="D6" s="1"/><c r="E6" s="1"/>', $rows);
            $dimension = 'A1:E6';
        }
        $sheet = str_replace('<sheetData>', '<dimension ref="'.$dimension.'"/><sheetData>', Workbook::sheet($rows));
        $workbook = Workbook::create(overrides: ['xl/worksheets/sheet1.xml' => $sheet]);
        $bytes = stream_get_contents($workbook);
        fclose($workbook);

        return $bytes;
    }
}
