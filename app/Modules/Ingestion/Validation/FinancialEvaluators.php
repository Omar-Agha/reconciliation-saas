<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Validation;

use App\Modules\Ingestion\Enums\ValidationFailure;
use App\Modules\Ingestion\Models\ImportValidation;

final readonly class FinancialEvaluators
{
    /** @param array<int,class-string<FinancialRowEvaluator>> $implementations */
    public function __construct(
        private int $current = FinancialRowValidator::VERSION,
        private array $implementations = [FinancialRowValidator::VERSION => FinancialRowValidator::class],
    ) {}

    public function currentVersion(): int
    {
        $this->implementation($this->current);

        return $this->current;
    }

    /** @param array<string,int> $bindings @param array<string,mixed> $settings */
    public function resolve(int $version, array $bindings, array $settings): FinancialRowEvaluator
    {
        $implementation = $this->implementation($version);

        return new $implementation($bindings, $settings);
    }

    /** @return array{bindings:array<string,int>,settings:array<string,mixed>} */
    public function pinnedMapping(ImportValidation $validation): array
    {
        $mapping = $validation->inline_mapping ?? $validation->mappingVersion()
            ->where('organization_id', $validation->organization_id)
            ->where('data_source_id', $validation->data_source_id)->first()?->configuration;

        if (! is_array($mapping['bindings'] ?? null) || ! is_array($mapping['settings'] ?? null)) {
            throw new ImportValidationException(ValidationFailure::Contract);
        }
        foreach ($mapping['bindings'] as $field => $position) {
            if (! is_string($field) || ! is_int($position) || $position < 1) {
                throw new ImportValidationException(ValidationFailure::Contract);
            }
        }

        return ['bindings' => $mapping['bindings'], 'settings' => $mapping['settings']];
    }

    /** @return class-string<FinancialRowEvaluator> */
    private function implementation(int $version): string
    {
        return $this->implementations[$version] ?? throw new ImportValidationException(ValidationFailure::Contract);
    }
}
