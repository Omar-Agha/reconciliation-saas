<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ImportFileFormat;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class ParserProfile
{
    public const VERSION = 1;

    private function __construct(public int $header, public ?string $delimiter, public ?string $worksheet) {}

    /** @param array<string, mixed> $options */
    public static function make(ImportFileFormat $format, array $options): self
    {
        $values = Validator::make($options, [
            'header' => ['required', 'integer', 'min:1', 'max:1048576'],
            'worksheet' => $format === ImportFileFormat::Xlsx ? ['nullable', 'string', 'max:31'] : ['prohibited'],
        ])->validate();

        $delimiter = $options['delimiter'] ?? null;
        if ($format === ImportFileFormat::Csv && ! in_array($delimiter, [',', ';', "\t"], true)) {
            throw ValidationException::withMessages(['delimiter' => __('Select a comma, semicolon, or tab delimiter.')]);
        }
        if ($format === ImportFileFormat::Xlsx && $delimiter !== null) {
            throw ValidationException::withMessages(['delimiter' => __('A delimiter is only supported for CSV.')]);
        }

        return new self((int) $values['header'], is_string($delimiter) ? $delimiter : null, $values['worksheet'] ?? null);
    }

    /** @return array{header:int, delimiter?:string, worksheet?:string} */
    public function toArray(): array
    {
        return ['header' => $this->header] + ($this->delimiter === null ? [] : ['delimiter' => $this->delimiter])
            + ($this->worksheet === null ? [] : ['worksheet' => $this->worksheet]);
    }
}
