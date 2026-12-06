<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\ImportBatchResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Ingestion\MappingInputs;
use App\Filament\Customer\Resources\ImportBatchResource;
use App\Models\User;
use App\Modules\Ingestion\Enums\ValidationDiagnostic;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Queries\ImportPreviewQuery;
use App\Modules\Ingestion\Queries\ImportValidationQuery;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\Locked;

final class ViewValidation extends ViewRecord
{
    protected static string $resource = ImportBatchResource::class;

    protected string $view = 'filament.customer.ingestion.validation';

    #[Locked]
    public int $validationId;

    public function mount(int|string $record, int|string|null $validation = null): void
    {
        abort_unless(is_scalar($validation) && ctype_digit((string) $validation) && (int) $validation > 0, 404);
        $this->validationId = (int) $validation;
        parent::mount($record);
    }

    public function getTitle(): string
    {
        return __('Validation results');
    }

    protected function getViewData(): array
    {
        $record = $this->getRecord();
        abort_unless($record instanceof ImportBatch, 404);
        $batch = ImportBatchResource::getEloquentQuery()->findOrFail($record->id);
        $validation = $batch->validations()->with('mappingVersion.template')->findOrFail($this->validationId);
        $publication = $validation->publication();
        $fields = MappingInputs::fields();
        $codes = collect(ValidationDiagnostic::cases())->mapWithKeys(fn (ValidationDiagnostic $code): array => [$code->value => $code->message()])->all();
        $severities = ['error' => __('Blocking error'), 'warning' => __('Warning')];
        $filters = [];
        foreach (['severity' => $severities, 'field' => $fields, 'code' => $codes] as $key => $allowed) {
            $value = request()->query($key);
            if (is_string($value) && isset($allowed[$value])) {
                $filters[$key] = $value;
            }
        }
        $inputPosition = request()->query('position');
        $position = is_string($inputPosition) && preg_match('/^[1-9][0-9]{0,6}$/D', $inputPosition)
            && (int) $inputPosition <= 1048576 ? (int) $inputPosition : null;
        $diagnostics = $validation->summary === null ? null : app(CustomerAccess::class)->run(
            fn (User $actor) => app(ImportValidationQuery::class)->diagnostics($actor, $batch->id, $validation->id, $filters, $position),
        );
        $parameters = $filters + ($position === null ? [] : ['position' => $position]);
        $raw = ImportBatchResource::can('download', $batch);
        $rows = $raw && request()->query('source') === '1' ? app(CustomerAccess::class)->run(
            fn (User $actor) => app(ImportPreviewQuery::class)->source($actor, $batch->id, $validation->id, $position),
        ) : null;
        $parserMetadata = $rows === null ? [] : $publication->metadata();
        $rows?->appends($parameters + ['source' => 1])->fragment('source-preview');
        $diagnostics?->appends($parameters + ($rows === null ? [] : ['source' => 1]))->fragment('row-diagnostics');

        return compact('batch', 'validation', 'diagnostics', 'fields', 'codes', 'severities', 'filters', 'position', 'publication', 'rows', 'raw', 'parserMetadata');
    }
}
