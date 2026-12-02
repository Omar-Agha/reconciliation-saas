<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Models\ImportBatch;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ImportBatch> */
final class ImportBatchFactory extends Factory
{
    protected $model = ImportBatch::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'data_source_id' => DataSource::factory(),
            'organization_id' => fn (array $attributes): int => DataSource::query()->findOrFail($attributes['data_source_id'])->organization_id,
            'uploaded_by_user_id' => User::factory(),
            'original_filename' => 'synthetic.csv',
            'file_format' => ImportFileFormat::Csv,
            'file_size' => 1,
            'file_sha256' => hash('sha256', Str::uuid()->toString()),
            'storage_disk' => 'ingestion',
            'object_key' => fn (array $attributes): string => 'originals/'.$attributes['organization_id'].'/'.Str::uuid(),
            'uploaded_at' => now(),
            'status' => ImportBatchStatus::Uploaded,
            'evidence_check_due_at' => now(),
        ];
    }
}
