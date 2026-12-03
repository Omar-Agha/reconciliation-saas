<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ParsingFailure;
use Closure;
use Generator;
use XMLReader;

final class XlsxParser implements SourceParser
{
    private const SHEET = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const CONTENT = 'http://schemas.openxmlformats.org/package/2006/content-types';

    public function parse($snapshot, ParserProfile $profile, ParseLimits $limits, Closure $accept): array
    {
        $archive = new WorkbookArchive($snapshot, $limits);
        try {
            $parts = $this->workbookParts($archive, $limits);
            [$sheets, $dateSystem] = $this->worksheets($archive, $parts, $limits);
            if ($profile->worksheet !== null) {
                $sheets = array_values(array_filter($sheets, static fn (array $sheet): bool => $sheet['name'] === $profile->worksheet));
            }
            if (count($sheets) !== 1) {
                throw new ParseException(ParsingFailure::WorksheetRequired);
            }
            $sheet = $sheets[0];
            $strings = $this->sharedStrings($archive, $this->part($parts, 'sharedStrings'), $limits);
            $styles = $this->styles($archive, $this->part($parts, 'styles'), $limits);
            $table = new SourceTable($profile->header, $accept);
            foreach ($this->rows($archive, $sheet['path'], $strings, $styles, $limits) as $record) {
                $table->add($record);
            }

            unset($sheet['path']);

            return $table->metadata() + ['worksheet' => $sheet, 'date_system' => $dateSystem, 'styles' => $styles];
        } finally {
            $archive->close();
        }
    }

    /** @param resource $snapshot @return list<string> */
    public function inspect($snapshot, ParseLimits $limits): array
    {
        $archive = new WorkbookArchive($snapshot, $limits);
        try {
            [$sheets] = $this->worksheets($archive, $this->workbookParts($archive, $limits), $limits);

            return array_column($sheets, 'name');
        } finally {
            $archive->close();
        }
    }

    /** @return array<string,array{string,string}> */
    private function workbookParts(WorkbookArchive $archive, ParseLimits $limits): array
    {
        $this->checkContentTypes($archive);
        $package = $this->relationships($archive, $limits, '_rels/.rels');
        if (count(array_filter($package, static fn (array $part): bool => $part === ['officeDocument', 'xl/workbook.xml'])) !== 1) {
            throw new ParseException(ParsingFailure::Unsupported);
        }

        return $this->relationships($archive, $limits, 'xl/_rels/workbook.xml.rels', 'xl/');
    }

    /** @return Generator<int, XMLReader> */
    private function nodes(WorkbookArchive $archive, string $part, string $root, string $namespace = self::SHEET): Generator
    {
        $seen = false;
        foreach ($archive->xml($part) as $node) {
            if ($node->nodeType === XMLReader::ELEMENT && $node->depth === 0) {
                if ($node->localName !== $root || $node->namespaceURI !== $namespace) {
                    throw new ParseException(ParsingFailure::Unsupported);
                }
                $seen = true;
            }
            if ($seen) {
                yield $node;
            }
        }
        if (! $seen) {
            throw new ParseException(ParsingFailure::Malformed);
        }
    }

    private function checkContentTypes(WorkbookArchive $archive): void
    {
        $workbookType = false;
        foreach ($this->nodes($archive, '[Content_Types].xml', 'Types', self::CONTENT) as $node) {
            if ($node->nodeType !== XMLReader::ELEMENT || $node->depth !== 1 || $node->namespaceURI !== self::CONTENT) {
                continue;
            }

            $type = strtolower((string) $node->getAttribute('ContentType'));
            if (preg_match('/macroenabled|vbaproject|oleobject|activex|externallink/', $type)) {
                throw new ParseException(ParsingFailure::Unsupported);
            }
            if ($node->getAttribute('PartName') === '/xl/workbook.xml') {
                $workbookType = $type === 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';
            }
        }
        if (! $workbookType) {
            throw new ParseException(ParsingFailure::Unsupported);
        }
    }

    /** @return array<string, array{string,string}> */
    private function relationships(WorkbookArchive $archive, ParseLimits $limits, string $file, string $relativeTo = ''): array
    {
        $parts = [];
        foreach ($this->nodes($archive, $file, 'Relationships', self::PACKAGE) as $node) {
            if ($node->nodeType !== XMLReader::ELEMENT || $node->depth !== 1) {
                continue;
            }
            $limits->check(count($parts) < $limits->zipEntries);
            $id = $node->getAttribute('Id');
            $type = (string) $node->getAttribute('Type');
            $target = (string) $node->getAttribute('Target');
            $target = str_starts_with($target, '/') ? substr($target, 1) : $relativeTo.$target;
            if ($node->localName !== 'Relationship' || $node->namespaceURI !== self::PACKAGE
                || $id === null || ! preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,127}$/D', $id)
                || isset($parts[$id]) || ! WorkbookArchive::validPath($target)
                || ! in_array($node->getAttribute('TargetMode'), [null, 'Internal'], true)
                || (! str_starts_with($type, self::REL.'/') && ! str_starts_with($type, self::PACKAGE.'/'))
                || preg_match('/external|oleObject|vbaProject|activeX|package$/i', $type)) {
                throw new ParseException(ParsingFailure::Unsupported);
            }
            $parts[$id] = [substr($type, strrpos($type, '/') + 1), $target];
        }

        return $parts;
    }

    /** @param array<string,array{string,string}> $parts */
    private function part(array $parts, string $type): ?string
    {
        $matches = array_values(array_filter($parts, static fn (array $part): bool => $part[0] === $type));
        if (count($matches) > 1) {
            throw new ParseException(ParsingFailure::Malformed);
        }

        return $matches[0][1] ?? null;
    }

    /**
     * @param  array<string,array{string,string}>  $parts
     * @return array{list<array{name:string,sheet_id:string,relationship_id:string,path:string}>,string}
     */
    private function worksheets(WorkbookArchive $archive, array $parts, ParseLimits $limits): array
    {
        $dateSystem = '1900';
        $seenProperties = false;
        $sheets = [];
        $names = [];
        $identifiers = [];
        $inSheets = false;
        foreach ($this->nodes($archive, 'xl/workbook.xml', 'workbook') as $node) {
            if ($node->namespaceURI !== self::SHEET) {
                continue;
            }
            if ($node->depth === 1 && $node->localName === 'sheets') {
                $inSheets = $node->nodeType === XMLReader::ELEMENT;
            }
            if ($node->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($node->depth === 1 && $node->localName === 'workbookPr') {
                $date1904 = $node->getAttribute('date1904');
                if ($seenProperties || ! in_array($date1904, [null, '0', 'false', '1', 'true'], true)) {
                    throw new ParseException(ParsingFailure::Malformed);
                }
                $seenProperties = true;
                $dateSystem = in_array($date1904, ['1', 'true'], true) ? '1904' : '1900';
            }
            if ($node->depth !== 2 || ! $inSheets || $node->localName !== 'sheet') {
                continue;
            }

            $name = $node->getAttribute('name');
            $id = $node->getAttribute('sheetId');
            $relation = $node->getAttributeNs('id', self::REL);
            if ($name === null || $name === '' || mb_strlen($name) > 31 || $id === null
                || ! preg_match('/^[1-9][0-9]{0,9}$/D', $id) || $relation === null
                || ! isset($parts[$relation]) || isset($identifiers[$id]) || isset($names[mb_strtolower($name)])) {
                throw new ParseException(ParsingFailure::Malformed);
            }
            $names[mb_strtolower($name)] = $identifiers[$id] = true;
            $limits->check(count($names) <= $limits->zipEntries);
            if ($parts[$relation][0] === 'worksheet' && in_array($node->getAttribute('state'), [null, 'visible'], true)) {
                $sheets[] = ['name' => $name, 'sheet_id' => $id, 'relationship_id' => $relation, 'path' => $parts[$relation][1]];
            }
        }

        return [$sheets, $dateSystem];
    }

    /** @return list<string> */
    private function sharedStrings(WorkbookArchive $archive, ?string $path, ParseLimits $limits): array
    {
        if ($path === null) {
            return [];
        }

        $strings = [];
        $total = 0;
        $text = null;
        $textDepth = null;
        $rich = false;
        foreach ($this->nodes($archive, $path, 'sst') as $node) {
            if ($node->depth === 1 && $node->localName === 'si' && $node->namespaceURI === self::SHEET) {
                if ($node->nodeType === XMLReader::ELEMENT) {
                    $text = '';
                }
                if ($node->isEmptyElement || $node->nodeType === XMLReader::END_ELEMENT) {
                    $total += strlen($text ?? '');
                    $limits->check(count($strings) < $limits->sharedStrings && $total <= $limits->sharedBytes);
                    $strings[] = $text ?? '';
                    $text = null;
                }
            } elseif ($text !== null) {
                $this->stringText($node, 2, $text, $textDepth, $rich, $limits);
            }
        }

        return $strings;
    }

    private function stringText(XMLReader $node, int $depth, string &$text, ?int &$textDepth, bool &$rich, ParseLimits $limits): void
    {
        if ($node->namespaceURI === self::SHEET && $node->localName === 'r' && $node->depth === $depth) {
            $rich = $node->nodeType === XMLReader::ELEMENT && ! $node->isEmptyElement;
        }
        if ($node->namespaceURI === self::SHEET && $node->localName === 't') {
            if ($node->nodeType === XMLReader::ELEMENT && ! $node->isEmptyElement
                && ($node->depth === $depth || ($node->depth === $depth + 1 && $rich))) {
                $textDepth = $node->depth;
            } elseif ($node->nodeType === XMLReader::END_ELEMENT && $node->depth === $textDepth) {
                $textDepth = null;
            }
        }
        if ($textDepth !== null && $node->depth === $textDepth + 1 && $this->isText($node)) {
            $text .= $node->value;
            $limits->check(strlen($text) <= $limits->cellBytes);
        }
    }

    /** @return list<array{number_format_id:int,format_code:?string,date_formatted:bool}> */
    private function styles(WorkbookArchive $archive, ?string $path, ParseLimits $limits): array
    {
        if ($path === null) {
            return [];
        }
        $styles = [];
        $custom = [];
        $parent = '';
        foreach ($this->nodes($archive, $path, 'styleSheet') as $node) {
            if ($node->namespaceURI !== self::SHEET || $node->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($node->depth === 1) {
                $parent = $node->localName;
            } elseif ($node->depth === 2 && $parent === 'numFmts' && $node->localName === 'numFmt') {
                $id = $this->unsigned($node->getAttribute('numFmtId'));
                $code = $node->getAttribute('formatCode') ?? throw new ParseException(ParsingFailure::Malformed);
                $limits->check(strlen($code) <= 1024 && count($custom) < 4096);
                if (isset($custom[$id])) {
                    throw new ParseException(ParsingFailure::Malformed);
                }
                $custom[$id] = $code;
            } elseif ($node->depth === 2 && $parent === 'cellXfs' && $node->localName === 'xf') {
                $limits->check(count($styles) < 4096);
                $styles[] = $this->unsigned($node->getAttribute('numFmtId') ?? '0');
            }
        }

        return array_map(static function (int $id) use ($custom): array {
            $code = $custom[$id] ?? null;
            $tokens = preg_replace('/"[^"]*"|\\\\.|\[[^hms\]][^\]]*\]/i', '', $code ?? '') ?? '';

            return ['number_format_id' => $id, 'format_code' => $code, 'date_formatted' => $code === null
                ? in_array($id, [...range(14, 22), ...range(27, 36), ...range(45, 47), ...range(50, 58)], true)
                : preg_match('/[ymdhs]/i', $tokens) === 1];
        }, $styles);
    }

    /**
     * @param  list<string>  $strings
     * @param  list<array{number_format_id:int,format_code:?string,date_formatted:bool}>  $styles
     * @return Generator<int, SourceRecord>
     */
    private function rows(WorkbookArchive $archive, string $path, array $strings, array $styles, ParseLimits $limits): Generator
    {
        $seenData = $inData = false;
        $position = $count = $column = $rowBytes = 0;
        $cells = null;
        $cell = null;
        foreach ($this->nodes($archive, $path, 'worksheet') as $node) {
            if ($node->depth === 1 && $node->namespaceURI === self::SHEET) {
                if ($node->localName === 'sheetData') {
                    if ($node->nodeType === XMLReader::ELEMENT) {
                        if ($seenData) {
                            throw new ParseException(ParsingFailure::Malformed);
                        }
                        $seenData = true;
                        $inData = ! $node->isEmptyElement;
                    } elseif ($node->nodeType === XMLReader::END_ELEMENT) {
                        $inData = false;
                    }
                } elseif ($node->localName === 'dimension' && $node->nodeType === XMLReader::ELEMENT) {
                    $range = explode(':', (string) $node->getAttribute('ref'));
                    if (count($range) > 2) {
                        throw new ParseException(ParsingFailure::Malformed);
                    }
                    foreach ($range as $coordinate) {
                        $this->coordinate($coordinate, $limits);
                    }
                }
            }
            if (! $inData) {
                continue;
            }
            if ($node->nodeType === XMLReader::ELEMENT && $node->depth === 2
                && ($node->namespaceURI !== self::SHEET || $node->localName !== 'row')) {
                throw new ParseException(ParsingFailure::Unsupported);
            }
            if ($cells !== null && $node->nodeType === XMLReader::ELEMENT && $node->depth === 3
                && ($node->namespaceURI !== self::SHEET || $node->localName !== 'c')) {
                throw new ParseException(ParsingFailure::Unsupported);
            }
            if ($node->depth === 2 && $node->namespaceURI === self::SHEET && $node->localName === 'row') {
                if ($node->nodeType === XMLReader::ELEMENT) {
                    $next = $this->unsigned($node->getAttribute('r') ?? (string) ($position + 1));
                    if ($next <= $position || $next > 1048576) {
                        throw new ParseException(ParsingFailure::Malformed);
                    }
                    $limits->check(++$count <= $limits->records && $next <= $limits->records);
                    $position = $next;
                    $column = $rowBytes = 0;
                    $cells = [];
                }
                if ($node->isEmptyElement || $node->nodeType === XMLReader::END_ELEMENT) {
                    yield new SourceRecord($position, $cells ?? []);
                    $cells = null;
                }
            } elseif ($cells !== null && $node->depth === 3 && $node->namespaceURI === self::SHEET && $node->localName === 'c') {
                if ($node->nodeType === XMLReader::ELEMENT) {
                    $reference = $node->getAttribute('r');
                    [$nextColumn, $row] = $reference === null ? [$column + 1, $position] : $this->coordinate($reference, $limits);
                    if ($nextColumn <= $column || $row !== $position) {
                        throw new ParseException(ParsingFailure::Malformed);
                    }
                    $limits->check($nextColumn <= $limits->columns);
                    $column = $nextColumn;
                    $index = $node->getAttribute('s');
                    $style = $index === null ? null : $this->unsigned($index);
                    if ($style !== null && ! isset($styles[$style])) {
                        throw new ParseException(ParsingFailure::Malformed);
                    }
                    $cell = new WorksheetCell($column, $node->getAttribute('t') ?? 'n', $style);
                }
                if (($node->isEmptyElement || $node->nodeType === XMLReader::END_ELEMENT) && $cell !== null) {
                    [$kind, $value] = $this->cell($cell->type, $cell->raw, $cell->inline ? $cell->text : null, $cell->formula, $strings,
                        $styles[$cell->style ?? 0]['date_formatted'] ?? false);
                    $rowBytes += strlen($value ?? '') + 32;
                    $limits->check($rowBytes <= $limits->recordBytes);
                    $cells[] = ['column' => $cell->column, 'type' => $kind, 'value' => $value] + ($cell->style === null ? [] : ['style' => $cell->style]);
                    $cell = null;
                }
            } elseif ($cell !== null) {
                $cell->read($node, $limits, $this->stringText(...));
            }
        }
        if (! $seenData) {
            throw new ParseException(ParsingFailure::Malformed);
        }
    }

    /** @param list<string> $strings @return array{string, ?string} */
    private function cell(string $type, ?string $raw, ?string $inline, bool $formula, array $strings, bool $dateStyle): array
    {
        if ($formula) {
            return ['formula', null];
        }
        if (! in_array($type, ['n', 's', 'inlineStr', 'str', 'b', 'e', 'd'], true)) {
            throw new ParseException(ParsingFailure::Unsupported);
        }
        if ($inline !== null) {
            if ($type !== 'inlineStr' || $raw !== null) {
                throw new ParseException(ParsingFailure::Malformed);
            }

            return ['inline_string', $inline];
        }
        if ($raw === null || $raw === '') {
            return ['empty', $raw];
        }

        return match ($type) {
            's' => ['shared_string', $strings[$this->unsigned($raw)] ?? throw new ParseException(ParsingFailure::Malformed)],
            'str' => ['text', $raw],
            'b' => in_array($raw, ['1', '0'], true) ? ['boolean', $raw] : throw new ParseException(ParsingFailure::Malformed),
            'e' => ['error', $raw],
            'd' => ['date_text', $raw],
            'n' => preg_match('/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $raw)
                ? [$dateStyle ? 'date_number' : 'number', $raw] : throw new ParseException(ParsingFailure::Malformed),
            default => throw new ParseException(ParsingFailure::Malformed),
        };
    }

    private function isText(XMLReader $node): bool
    {
        return in_array($node->nodeType, [XMLReader::TEXT, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true);
    }

    private function unsigned(?string $value): int
    {
        if ($value === null || ! preg_match('/^[0-9]{1,9}$/D', $value)) {
            throw new ParseException(ParsingFailure::Malformed);
        }

        return (int) $value;
    }

    /** @return array{int,int} */
    private function coordinate(string $reference, ParseLimits $limits): array
    {
        if (! preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,6})$/D', $reference, $match)) {
            throw new ParseException(ParsingFailure::Malformed);
        }
        $column = 0;
        foreach (str_split($match[1]) as $letter) {
            $column = $column * 26 + ord($letter) - 64;
        }
        $row = (int) $match[2];
        $limits->check($column <= min(16384, $limits->columns) && $row <= min(1048576, $limits->records));

        return [$column, $row];
    }
}
