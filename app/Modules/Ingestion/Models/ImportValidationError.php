<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $import_batch_id
 * @property int $import_validation_id
 * @property int $import_row_id
 * @property int $parsing_revision
 * @property list<array{code:string,severity:string,field:?string,column:?int}> $issues
 * @property int $source_position
 */
final class ImportValidationError extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['issues' => 'array'];
    }
}
