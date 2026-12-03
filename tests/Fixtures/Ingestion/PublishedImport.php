<?php

declare(strict_types=1);

namespace Tests\Fixtures\Ingestion;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Actions\StartImportParsing;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use App\Modules\Ingestion\Jobs\ParseImportBatch;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;

final class PublishedImport
{
    public static function create(User $actor, DataSource $source, string|UploadedFile $contents): ImportBatch
    {
        $file = $contents instanceof UploadedFile ? $contents : UploadedFile::fake()->createWithContent('ledger.csv', $contents);
        $batch = app(UploadImportBatch::class)->execute($actor, $source->organization_id, $source->id, $file)->batch;
        $options = $contents instanceof UploadedFile ? ['header' => 1, 'worksheet' => 'Ledger'] : ['header' => 1, 'delimiter' => ','];
        $batch = app(TenantContext::class)->runForMember($actor, $batch->organization_id,
            fn () => app(StartImportParsing::class)->execute($actor, $batch->id, $options));
        Bus::dispatchSync(new ParseImportBatch($batch->organization_id, $batch->id, $batch->processing_revision));

        return $batch->refresh();
    }
}
