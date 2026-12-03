<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Validation;

use DateTimeImmutable;
use DateTimeZone;

final readonly class FinancialDates
{
    private const DATE_FORMATS = ['Y-m-d', 'd/m/Y', 'm/d/Y', 'd-m-Y', 'm-d-Y', 'Y/m/d'];

    private const LOCAL_FORMATS = ['Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'd/m/Y H:i:s', 'm/d/Y H:i:s'];

    private const OFFSET_FORMAT = 'Y-m-d\TH:i:sP';

    private DateTimeZone $utc;

    /** @var list<int> */
    private array $offsets;

    /** @param list<array{at:int,offset:int}> $transitions */
    public function __construct(private string $format, private ?string $dateSystem, private array $transitions = [])
    {
        $this->utc = new DateTimeZone('UTC');
        $this->offsets = array_values(array_unique(array_column($transitions, 'offset')));
    }

    /** @return array<string, string> */
    public static function formatOptions(bool $workbook): array
    {
        $formats = [...self::DATE_FORMATS, ...self::LOCAL_FORMATS, self::OFFSET_FORMAT];
        $options = array_combine($formats, $formats);
        if ($workbook) {
            $options['excel_serial'] = __('Excel date serial (whole days)');
        }

        return $options;
    }

    public static function supports(string $format): bool
    {
        return in_array($format, [...self::DATE_FORMATS, ...self::LOCAL_FORMATS, self::OFFSET_FORMAT, 'excel_serial'], true);
    }

    public static function usesLocalTimezone(string $format): bool
    {
        return in_array($format, self::LOCAL_FORMATS, true);
    }

    /** @return list<array{at:int,offset:int}> */
    public static function captureTimezone(string $timezone): array
    {
        $start = (new DateTimeImmutable('1899-12-29T00:00:00Z'))->getTimestamp();
        $end = (new DateTimeImmutable('2200-01-03T00:00:00Z'))->getTimestamp();

        return array_map(static fn (array $transition): array => ['at' => $transition['ts'], 'offset' => $transition['offset']],
            (new DateTimeZone($timezone))->getTransitions($start, $end) ?: []);
    }

    /** @return array{kind:string,value:string,offset_seconds?:int}|null */
    public function interpret(string $value, string $type): ?array
    {
        if ($this->format === 'excel_serial') {
            return $this->excel($value, $type);
        }
        if (! in_array($type, ['text', 'shared_string', 'inline_string', 'date_text'], true) || strlen($value) > 32) {
            return null;
        }
        if ($this->format === self::OFFSET_FORMAT && str_ends_with($value, 'Z')) {
            $value = substr($value, 0, -1).'+00:00';
        }
        if ($this->format === self::OFFSET_FORMAT && ! preg_match('/[+-](?:0[0-9]|1[0-3]):[0-5][0-9]$|[+-]14:00$/D', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!'.$this->format, $value, $this->utc);
        if ($date === false || DateTimeImmutable::getLastErrors() !== false
            || $date->format($this->format) !== $value || (int) $date->format('Y') < 1) {
            return null;
        }

        if (in_array($this->format, self::DATE_FORMATS, true)) {
            return ['kind' => 'date', 'value' => $date->format('Y-m-d')];
        }
        if ($this->format === self::OFFSET_FORMAT) {
            $offset = $date->getOffset();
            $utc = $date->setTimezone($this->utc);
        } else {
            if ((int) $date->format('Y') < 1900 || (int) $date->format('Y') >= 2200) {
                return null;
            }
            $offset = $this->localOffset($date->getTimestamp());
            if ($offset === null) {
                return null;
            }
            $utc = $date->setTimestamp($date->getTimestamp() - $offset);
        }
        if ((int) $utc->format('Y') < 1 || (int) $utc->format('Y') > 9999) {
            return null;
        }

        return ['kind' => 'timestamp', 'value' => $utc->format('Y-m-d\TH:i:s\Z'), 'offset_seconds' => $offset];
    }

    private function localOffset(int $wallTime): ?int
    {
        $matches = [];
        foreach ($this->offsets as $offset) {
            $candidate = $wallTime - $offset;
            $low = 0;
            $high = count($this->transitions) - 1;
            while ($low <= $high) {
                $mid = intdiv($low + $high, 2);
                if ($this->transitions[$mid]['at'] <= $candidate) {
                    $low = $mid + 1;
                } else {
                    $high = $mid - 1;
                }
            }
            if ($high >= 0 && $this->transitions[$high]['offset'] === $offset) {
                $matches[] = $offset;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** @return array{kind:string,value:string}|null */
    private function excel(string $value, string $type): ?array
    {
        if (! in_array($type, ['number', 'date_number'], true) || ! in_array($this->dateSystem, ['1900', '1904'], true)) {
            return null;
        }
        $decimal = ExactDecimal::xlsx($value);
        if ($decimal === null || ! preg_match('/^\+?([0-9]+)(?:\.0+)?$/D', $decimal, $match)) {
            return null;
        }
        $digits = ltrim($match[1], '0');
        if (strlen($digits) > 7) {
            return null;
        }
        $serial = (int) $digits;
        if ($this->dateSystem === '1900') {
            if ($serial < 1 || $serial === 60 || $serial > 2958465) {
                return null;
            }
            $days = $serial - (int) ($serial > 60);
            $base = '1899-12-31';
        } else {
            if ($serial > 2957003) {
                return null;
            }
            $days = $serial;
            $base = '1904-01-01';
        }

        return ['kind' => 'date', 'value' => (new DateTimeImmutable($base, $this->utc))->modify('+'.$days.' days')->format('Y-m-d')];
    }
}
