<?php

declare(strict_types=1);

namespace App\Filament\Customer\Ingestion;

use App\Filament\Customer\CustomerAccess;
use App\Models\User;
use App\Modules\DataSources\Queries\DataSourceQuery;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Ingestion\Enums\ValidationFailure;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportValidation;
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
                $out[__(Str::headline($key))] = match (true) {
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
