<?php

declare(strict_types=1);

namespace App\Filament\Customer\Resources\ImportBatchResource\Pages;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Ingestion\MappingInputs;
use App\Filament\Customer\Resources\ImportBatchResource;
use App\Models\User;
use App\Modules\Ingestion\Enums\ValidationDiagnostic;
use App\Modules\Ingestion\Models\ImportBatch;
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
        $diagnostics = $validation->summary === null ? null : app(CustomerAccess::class)->run(
            fn (User $actor) => app(ImportValidationQuery::class)->diagnostics($actor, $batch->id, $validation->id, $filters),
        );
        $diagnostics?->appends($filters);

        return compact('batch', 'validation', 'diagnostics', 'fields', 'codes', 'severities', 'filters');
    }
}
