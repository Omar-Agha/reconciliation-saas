<?php

declare(strict_types=1);

namespace App\Filament\Customer\Ingestion;

use App\Filament\Customer\CustomerAccess;
use App\Models\User;
use App\Modules\DataSources\Queries\DataSourceQuery;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Ingestion\Enums\ValidationDiagnostic;
use App\Modules\Ingestion\Enums\ValidationFailure;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Parsing\ParseLimits;
use App\Modules\Tenancy\TenantContext;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class IngestionDisplay
{
    public static function status(ImportBatchStatus $status): string
    {
        return match ($status) {
            ImportBatchStatus::AwaitingMapping => __('Awaiting mapping'),
            default => __(Str::headline($status->value)),
        };
    }

    public static function color(ImportBatchStatus $status): string
    {
        return match ($status) {
            ImportBatchStatus::Failed => 'danger',
            ImportBatchStatus::AwaitingMapping, ImportBatchStatus::Ready => 'warning',
            ImportBatchStatus::Parsing, ImportBatchStatus::Validating => 'info',
            ImportBatchStatus::Prepared => 'success',
            default => 'gray',
        };
    }

    public static function failure(EvidenceFailure|ParsingFailure|ValidationFailure|null $failure): ?string
    {
        return match ($failure) {
            null => null,
            EvidenceFailure::Missing => __('The original file is unavailable. Contact support before retrying.'),
            EvidenceFailure::Mismatch => __('The original file failed integrity verification. Contact support before retrying.'),
            EvidenceFailure::Unreadable => __('The original file could not be read. Retry when storage is available.'),
            ValidationFailure::Infrastructure => __('Validation was interrupted. Retry to use the same mapping.'),
            ValidationFailure::Limit => __('Validation exceeded a processing limit. Use a smaller file or contact support.'),
            ValidationFailure::Contract => __('This validation configuration is unavailable. Return to mapping to choose a current configuration.'),
            default => $failure->message(),
        };
    }

    public static function outcome(ValidationStatus $status): string
    {
        return match ($status) {
            ValidationStatus::Passed => __('Passed'),
            ValidationStatus::Invalid => __('Needs correction'),
            ValidationStatus::Pending => __('Pending'),
            ValidationStatus::Failed => __('Failed'),
            ValidationStatus::Cancelled => __('Cancelled'),
        };
    }

    public static function mappingName(ImportValidation $validation): string
    {
        $version = $validation->mappingVersion;

        return $version === null
            ? __('Inline mapping')
            : __(':template · version :number', ['template' => $version->template->name, 'number' => $version->version_number]);
    }

    /** @return array{label:string,mode:string,time:?string,timeLabel:string,delayed:bool}|null */
    public static function processing(ImportBatch $batch): ?array
    {
        if (! in_array($batch->status, [ImportBatchStatus::Parsing, ImportBatchStatus::Validating], true)) {
            return null;
        }

        $now = now()->toImmutable();
        $lease = $batch->parse_lease_until;
        $created = $batch->status === ImportBatchStatus::Validating ? $batch->currentValidation?->created_at : null;
        $claimed = $lease?->greaterThan($now) === true;

        return [
            'label' => match (true) {
                $claimed => __($batch->status === ImportBatchStatus::Validating ? 'ingestion.active_validation' : 'ingestion.active_parsing'),
                $batch->parse_attempts > 0 => __('Waiting for another attempt'),
                default => __('Awaiting a worker'),
            },
            'mode' => $claimed ? 'active' : ($batch->parse_attempts > 0 ? 'retry' : 'queued'),
            'time' => ($claimed ? $lease->subSeconds(ParseLimits::LEASE_SECONDS) : $created)?->format('Y-m-d H:i:s T'),
            'timeLabel' => $claimed ? __('Current attempt started') : __('Validation requested'),
            'delayed' => ! $claimed && ($lease !== null
                || $batch->parse_due_at?->lessThanOrEqualTo($now->subMinutes(2)) === true
                || $created?->lessThanOrEqualTo($now->subMinutes(3)) === true),
        ];
    }

    public static function diagnosticGuidance(ValidationDiagnostic $diagnostic, ?string $field = null): ?string
    {
        return match ($diagnostic) {
            ValidationDiagnostic::MissingPosition, ValidationDiagnostic::RequiredValue => match ($field) {
                'transaction_date' => __('ingestion.guidance.missing_date'),
                'amount', 'debit', 'credit' => __('ingestion.guidance.missing_amount'),
                'currency' => __('ingestion.guidance.missing_currency'),
                default => __('ingestion.guidance.missing_value'),
            },
            ValidationDiagnostic::InvalidAmount => __('ingestion.guidance.invalid_amount'),
            ValidationDiagnostic::InvalidDate => __('ingestion.guidance.invalid_date'),
            ValidationDiagnostic::InvalidCurrency => __('ingestion.guidance.invalid_currency'),
            ValidationDiagnostic::InvalidDirection, ValidationDiagnostic::ConflictingDirection => __('ingestion.guidance.invalid_direction'),
            ValidationDiagnostic::ConflictingSides => __('ingestion.guidance.conflicting_sides'),
            ValidationDiagnostic::Formula => __('ingestion.guidance.formula'),
            ValidationDiagnostic::SpreadsheetError => __('ingestion.guidance.spreadsheet_error'),
            ValidationDiagnostic::UnsupportedType => __('ingestion.guidance.unsupported_type'),
            ValidationDiagnostic::WidthMismatch => __('ingestion.guidance.width_mismatch'),
            ValidationDiagnostic::DuplicateIdentifier => __('ingestion.guidance.duplicate_identifier'),
            ValidationDiagnostic::EmptyDataset => __('ingestion.guidance.empty_dataset'),
            default => null,
        };
    }

    /** @return array<string,string> */
    public static function amountModes(): array
    {
        return ['signed' => __('Signed amount'), 'unsigned' => __('Unsigned amount with direction'), 'paired' => __('Paired debit and credit')];
    }

    public static function direction(string $value): string
    {
        return match ($value) {
            'credit' => __('Credit'),
            'debit' => __('Debit'),
            default => $value,
        };
    }

    /** @param array<string,mixed> $settings @return array<string,string> */
    public static function settings(array $settings): array
    {
        $visible = Arr::only($settings, [
            'date_format', 'timezone', 'currency', 'amount_mode', 'positive_direction', 'debit_code', 'credit_code',
            'pair_policy', 'decimal_separator', 'grouping_separator', 'stable_external_id', 'date_system',
        ]);
        $out = [];
        foreach ($visible as $key => $value) {
            if ($value !== null && is_scalar($value)) {
                $label = match ($key) {
                    'amount_mode' => __('Amount convention'),
                    'positive_direction' => __('Positive amounts indicate'),
                    'pair_policy' => __('Paired amount rule'),
                    'grouping_separator' => __('Thousands separator'),
                    default => __(Str::headline($key)),
                };
                $out[$label] = match (true) {
                    $key === 'date_format' && $value === 'excel_serial' => __('Excel date serial (whole days)'),
                    $key === 'amount_mode' => self::amountModes()[$value] ?? (string) $value,
                    $key === 'positive_direction' => self::direction((string) $value),
                    $key === 'pair_policy' => self::pairPolicies()[$value] ?? (string) $value,
                    $value === true => __('Yes'),
                    $value === false => __('No'),
                    $value === ' ' => __('Space'),
                    $value === "\u{00a0}" => __('Non-breaking space'),
                    $value === "\u{202f}" => __('Narrow non-breaking space'),
                    default => (string) $value,
                };
            }
        }

        return $out;
    }

    /** @return array<string,string> */
    public static function pairPolicies(): array
    {
        return ['one_populated' => __('Exactly one side populated'), 'one_nonzero' => __('Exactly one nonzero side')];
    }

    public static function sourceFilter(): SelectFilter
    {
        return SelectFilter::make('data_source_id')->label(__('Data source'))
            ->relationship('dataSource', 'name', fn (Builder $query): Builder => app(CustomerAccess::class)->run(
                fn (User $actor, TenantContext $context): Builder => $query->where('data_sources.organization_id', $context->organizationId()),
            ))->searchable();
    }

    public static function sourceSelect(bool $activeOnly = true): Select
    {
        return Select::make('data_source_id')->label(__('Data source'))->native(false)->searchable()
            ->getSearchResultsUsing(fn (string $search): array => self::sourceOptions($activeOnly, $search))
            ->options(fn (): array => self::sourceOptions($activeOnly))
            ->getOptionLabelUsing(fn ($value): ?string => app(CustomerAccess::class)->run(
                fn (User $actor): ?string => app(DataSourceQuery::class)->forActor($actor)
                    ->when($activeOnly, fn ($query) => $query->whereNull('archived_at'))->find($value)?->name,
            ));
    }

    /** @return array<int,string> */
    public static function sourceOptions(bool $activeOnly = false, string $search = ''): array
    {
        return app(CustomerAccess::class)->run(fn (User $actor): array => app(DataSourceQuery::class)->forActor($actor)
            ->when($activeOnly, fn ($query) => $query->whereNull('archived_at'))
            ->when($search !== '', fn ($query) => $query->where('name', 'ilike', '%'.$search.'%'))
            ->orderBy('name')->limit(50)->pluck('name', 'id')->all());
    }

    public static function formError(ValidationException $exception, string $path): never
    {
        throw ValidationException::withMessages([$path => $exception->validator->errors()->first()]);
    }
}
