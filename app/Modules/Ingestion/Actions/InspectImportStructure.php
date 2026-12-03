<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Models\User;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Parsing\CsvParser;
use App\Modules\Ingestion\Parsing\ParseLimits;
use App\Modules\Ingestion\Parsing\ParserSpool;
use App\Modules\Ingestion\Parsing\XlsxParser;
use App\Modules\Ingestion\Queries\ImportBatchQuery;
use App\Modules\Ingestion\Storage\EvidenceStorage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class InspectImportStructure
{
    public function __construct(private ImportBatchQuery $query, private EvidenceStorage $storage) {}

    /** @return array{format:string, worksheets?:list<string>, csv_candidates?:list<array{delimiter:string,header:int,sampled_records:int,consistent_width:bool}>} */
    public function execute(User $actor, int $batchId): array
    {
        $batch = $this->query->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('parse', $batch);
        if ($batch->status !== ImportBatchStatus::Uploaded) {
            throw ValidationException::withMessages(['batch' => __('Only uploads pending parsing can be inspected.')]);
        }

        $limits = ParseLimits::configured();
        $limits->check($batch->file_size <= $limits->fileBytes);
        $spool = new ParserSpool;
        try {
            $snapshot = $this->storage->verifiedSnapshot($batch, $limits->check(...), $spool->stream);

            return ['format' => $batch->file_format->value] + match ($batch->file_format) {
                ImportFileFormat::Csv => ['csv_candidates' => (new CsvParser)->inspect($snapshot, $limits)],
                ImportFileFormat::Xlsx => ['worksheets' => (new XlsxParser)->inspect($snapshot, $limits)],
            };
        } finally {
            $spool->close();
        }
    }
}
