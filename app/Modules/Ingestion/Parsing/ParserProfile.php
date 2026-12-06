<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Enums\ParsingFailure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class ParserProfile
{
    public const LEGACY_VERSION = 1;

    public const FINANCIAL_BLANK_VERSION = 2;

    public const VERSION = self::FINANCIAL_BLANK_VERSION;

    private function __construct(public int $header, public ?string $delimiter, public ?string $worksheet, public int $version) {}

    /** @param array<string, mixed> $options */
    public static function make(ImportFileFormat $format, array $options, ?int $version = self::VERSION): self
    {
        if ($version === null) {
            throw new ParseException(ParsingFailure::Infrastructure);
        }
        if (! in_array($version, self::supportedVersions(), true)) {
            throw new ParseException(ParsingFailure::VersionUnavailable);
        }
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

        return new self((int) $values['header'], is_string($delimiter) ? $delimiter : null, $values['worksheet'] ?? null, $version);
    }

    /** @return list<int> */
    public static function supportedVersions(): array
    {
        return [self::LEGACY_VERSION, self::VERSION];
    }

    public static function layoutVersion(?int $version): ?int
    {
        // Version 2 changes row inclusion only. Positional mapping remains compatible for identical structures.
        return $version === self::FINANCIAL_BLANK_VERSION ? self::LEGACY_VERSION : $version;
    }

    public function skipsFinanciallyEmptyRows(): bool
    {
        return $this->version === self::FINANCIAL_BLANK_VERSION;
    }

    /** @return array{header:int, delimiter?:string, worksheet?:string} */
    public function toArray(): array
    {
        return ['header' => $this->header] + ($this->delimiter === null ? [] : ['delimiter' => $this->delimiter])
            + ($this->worksheet === null ? [] : ['worksheet' => $this->worksheet]);
    }
}
