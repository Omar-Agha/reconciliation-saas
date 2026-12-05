<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ParsingFailure;
use Closure;
use Generator;

final class CsvParser implements SourceParser
{
    public function parse($snapshot, ParserProfile $profile, ParseLimits $limits, Closure $accept): array
    {
        $table = new SourceTable($profile, $accept);
        $delimiter = $profile->delimiter ?? throw new ParseException(ParsingFailure::Malformed);

        foreach ($this->records($snapshot, $delimiter, $limits) as $record) {
            $table->add($record);
        }

        return $table->metadata();
    }

    /**
     * @param  resource  $snapshot
     * @return list<array{delimiter:string,header:int,sampled_records:int,consistent_width:bool}>
     */
    public function inspect($snapshot, ParseLimits $limits): array
    {
        $candidates = [];
        foreach ([',', ';', "\t"] as $delimiter) {
            rewind($snapshot);
            $header = $width = $count = 0;
            $consistent = true;
            try {
                foreach ($this->records($snapshot, $delimiter, $limits) as $record) {
                    if ($record->cells !== []) {
                        if ($header === 0) {
                            $header = $record->position;
                            $width = $record->width();
                        }
                        $count++;
                        $consistent = $consistent && $width === $record->width();
                    }
                    if ($record->position >= min(20, $limits->records)) {
                        break;
                    }
                }
            } catch (ParseException $exception) {
                $limits->check();
                if (! in_array($exception->failure, [ParsingFailure::Malformed, ParsingFailure::Limit], true)) {
                    throw $exception;
                }

                continue;
            }
            if ($header > 0) {
                $candidates[] = ['delimiter' => $delimiter, 'header' => $header, 'sampled_records' => $count,
                    'consistent_width' => $consistent && $width > 1];
            }
        }

        return $candidates;
    }

    /** @param resource $stream @return Generator<int, SourceRecord> */
    private function records($stream, string $delimiter, ParseLimits $limits): Generator
    {
        $field = '';
        $cells = [];
        $state = 'start';
        $bytes = 0;
        $quotedEmpty = false;
        $position = $line = $firstLine = 1;

        foreach ($this->tokens($stream, $delimiter, $limits) as $token) {
            $newline = $token === "\n" || $token === "\r" || $token === "\r\n";

            if ($newline && $state !== 'quoted') {
                $limits->check($position <= $limits->records);
                if ($bytes > 0) {
                    $this->cell($cells, $field, $limits);
                }
                yield new SourceRecord($position++, $cells, $firstLine, $line++, $quotedEmpty || ($state === 'closed' && $field === ''));
                $firstLine = $line;
                $cells = [];
                $bytes = 0;
                $quotedEmpty = false;
                $field = '';
                $state = 'start';

                continue;
            }

            $bytes += strlen($token);
            if ($bytes > $limits->recordBytes) {
                throw new ParseException(ParsingFailure::Limit);
            }
            if ($newline) {
                $line++;
            }
            if ($token === '"') {
                switch ($state) {
                    case 'start':
                        $state = 'quoted';

                        continue 2;
                    case 'quoted':
                        $state = 'closed';

                        continue 2;
                    case 'closed':
                        $state = 'quoted';
                        break;
                    default:
                        throw new ParseException(ParsingFailure::Malformed);
                }
            } elseif ($token === $delimiter && $state !== 'quoted') {
                $this->cell($cells, $field, $limits);
                $quotedEmpty = $quotedEmpty || ($state === 'closed' && $field === '');
                $field = '';
                $state = 'start';

                continue;
            } elseif ($state === 'closed') {
                throw new ParseException(ParsingFailure::Malformed);
            } elseif ($state === 'start') {
                $state = 'plain';
            }

            $field .= $token;
            if (strlen($field) > $limits->cellBytes) {
                throw new ParseException(ParsingFailure::Limit);
            }
        }

        if ($state === 'quoted') {
            throw new ParseException(ParsingFailure::Malformed);
        }

        if ($bytes > 0) {
            $limits->check($position <= $limits->records);
            $this->cell($cells, $field, $limits);
            yield new SourceRecord($position, $cells, $firstLine, $line, $quotedEmpty || ($state === 'closed' && $field === ''));
        }
    }

    /** @param list<array{column:int,type:string,value:string|null,style?:int}> $cells */
    private function cell(array &$cells, string $value, ParseLimits $limits): void
    {
        if (count($cells) >= $limits->columns) {
            throw new ParseException(ParsingFailure::Limit);
        }
        if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new ParseException(ParsingFailure::InvalidEncoding);
        }

        $cells[] = ['column' => count($cells) + 1, 'type' => $value === '' ? 'empty' : 'text', 'value' => $value];
    }

    /** @param resource $stream @return Generator<int, string> */
    private function tokens($stream, string $delimiter, ParseLimits $limits): Generator
    {
        $first = true;
        $pending = '';
        $pattern = '/(\r\n|[\r\n"'.preg_quote($delimiter, '/').'])/';

        while (! feof($stream)) {
            $limits->check();
            $buffer = @fread($stream, 65536);
            if ($buffer === false || ($buffer === '' && ! feof($stream))) {
                throw new ParseException(ParsingFailure::Infrastructure);
            }
            if ($first) {
                $buffer = str_starts_with($buffer, "\xef\xbb\xbf") ? substr($buffer, 3) : $buffer;
                $first = false;
            }
            $buffer = $pending.$buffer;
            $pending = str_ends_with($buffer, "\r") ? "\r" : '';
            if ($pending !== '') {
                $buffer = substr($buffer, 0, -1);
            }

            yield from preg_split($pattern, $buffer, flags: PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        }

        if ($pending !== '') {
            yield $pending;
        }
    }
}
