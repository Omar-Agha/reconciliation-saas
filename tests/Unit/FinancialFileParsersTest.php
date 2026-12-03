<?php

declare(strict_types=1);

use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Ingestion\Parsing\CsvParser;
use App\Modules\Ingestion\Parsing\ParseException;
use App\Modules\Ingestion\Parsing\ParseLimits;
use App\Modules\Ingestion\Parsing\ParserProfile;
use App\Modules\Ingestion\Parsing\ParserSpool;
use App\Modules\Ingestion\Parsing\SourceRecord;
use App\Modules\Ingestion\Parsing\XlsxParser;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Fixtures\Ingestion\Workbook;
use Tests\TestCase;

uses(TestCase::class);

/** @return array{array<string,mixed>,list<SourceRecord>} */
function parseSyntheticCsv(string $contents, string $delimiter = ',', ?ParseLimits $limits = null): array
{
    $stream = tmpfile();
    fwrite($stream, $contents);
    rewind($stream);
    $rows = [];
    try {
        $metadata = (new CsvParser)->parse($stream, ParserProfile::make(ImportFileFormat::Csv, ['header' => 1, 'delimiter' => $delimiter]),
            $limits ?? new ParseLimits, function (SourceRecord $row) use (&$rows): void {
                $rows[] = $row;
            });

        return [$metadata, $rows];
    } finally {
        fclose($stream);
    }
}

/** @param resource $stream @return array{array<string,mixed>,list<SourceRecord>} */
function parseSyntheticXlsx($stream, ?string $sheet = null, ?ParseLimits $limits = null): array
{
    $rows = [];
    try {
        $metadata = (new XlsxParser)->parse($stream, ParserProfile::make(ImportFileFormat::Xlsx, ['header' => 1, 'worksheet' => $sheet]),
            $limits ?? new ParseLimits, function (SourceRecord $row) use (&$rows): void {
                $rows[] = $row;
            });

        return [$metadata, $rows];
    } finally {
        fclose($stream);
    }
}

it('preserves CSV positional headers, exact text, blank positions and multiline line spans', function (): void {
    [$metadata, $rows] = parseSyntheticCsv("\xef\xbb\xbfref,amount,amount,\r\n\r\n0001,0.1000000000000000001,\"قهوة, \"\"café\"\"\r\nnext\",\r\n 002 ,+01.00\r\n");
    expect(array_column($metadata['header']['cells'], 'value'))->toBe(['ref', 'amount', 'amount', ''])
        ->and($metadata['record_count'])->toBe(2)
        ->and($metadata['blank_records'])->toBe(1)
        ->and($metadata['warnings'])->toBe(['width_mismatch' => 1])
        ->and([$rows[0]->position, $rows[0]->firstLine, $rows[0]->lastLine])->toBe([3, 3, 4])
        ->and(array_column($rows[0]->cells, 'value'))->toBe(['0001', '0.1000000000000000001', "قهوة, \"café\"\r\nnext", ''])
        ->and(array_column($rows[1]->cells, 'value'))->toBe([' 002 ', '+01.00']);
});

it('supports explicitly configured CSV dialects', function (string $delimiter): void {
    [, $rows] = parseSyntheticCsv("a{$delimiter}b\n\"x{$delimiter}y\"{$delimiter}\"z\"", $delimiter);
    expect(array_column($rows[0]->cells, 'value'))->toBe(["x{$delimiter}y", 'z']);
})->with([',', ';', "\t"]);

it('rejects malformed, non UTF-8 and oversized CSV while preserving no partial publication', function (string $content, ParseLimits $limits, ParsingFailure $failure): void {
    expect(fn () => parseSyntheticCsv($content, ',', $limits))->toThrow(ParseException::class, $failure->message());
})->with([
    'invalid UTF-8' => ["h\n\xff\n", new ParseLimits, ParsingFailure::InvalidEncoding],
    'unterminated quotes' => ["h\n\"x\n", new ParseLimits, ParsingFailure::Malformed],
    'post quote junk' => ["h\n\"x\"z", new ParseLimits, ParsingFailure::Malformed],
    'oversized field' => ["h\n1234", new ParseLimits(cellBytes: 3), ParsingFailure::Limit],
    'oversized record' => ["h\na,b,c", new ParseLimits(recordBytes: 4), ParsingFailure::Limit],
    'oversized width' => ["h\na,b", new ParseLimits(columns: 1), ParsingFailure::Limit],
    'record count' => ["h\na\nb", new ParseLimits(records: 2), ParsingFailure::Limit],
    'null byte' => ["h\na\0b\n", new ParseLimits, ParsingFailure::InvalidEncoding],
]);

it('extracts XLSX typed cells and exact numeric XML without collapsing sparse positions', function (): void {
    [$metadata, $rows] = parseSyntheticXlsx(Workbook::create());
    expect($metadata['worksheet'])->toBe(['name' => 'Ledger', 'sheet_id' => '1', 'relationship_id' => 'rId1'])
        ->and($metadata['date_system'])->toBe('1904')
        ->and($metadata['column_count'])->toBe(11)
        ->and(array_column($metadata['header']['cells'], 'value'))->toBe(['reference', 'amount', 'amount', ''])
        ->and($rows[0]->position)->toBe(3)
        ->and(array_column($rows[0]->cells, 'column'))->toBe([1, 2, 3, 5, 6, 7, 8, 9, 10, 11])
        ->and(array_column($rows[0]->cells, 'type'))->toBe(['shared_string', 'number', 'number', 'number', 'date_number', 'boolean', 'error', 'empty', 'inline_string', 'empty'])
        ->and(array_column($rows[0]->cells, 'value'))->toBe(['0001X', '0.1000000000000000001', '9007199254740993', '-1.2323000E+13', '45211.7500', '1', '#N/A', null, ' ١ café', '']);
});

it('checks the locked OpenSpout reader against exact lexical workbook fixtures', function (): void {
    $stream = Workbook::create();
    $reader = new Reader;
    $reader->open(stream_get_meta_data($stream)['uri']);
    $values = [];
    try {
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $values = $row->toArray();
            }
            break;
        }
    } finally {
        $reader->close();
        fclose($stream);
    }
    expect($values[1])->toBe(0.1)
        ->and($values[2])->toBe(9007199254740993)
        ->and($values[4])->toBe(-12323000000000);
});

it('requires explicit selection when multiple worksheets are visible', function (): void {
    expect(fn () => parseSyntheticXlsx(Workbook::create(multiple: true)))
        ->toThrow(ParseException::class, ParsingFailure::WorksheetRequired->message());
    [$metadata, $rows] = parseSyntheticXlsx(Workbook::create(multiple: true), 'Other');
    expect($metadata['worksheet']['name'])->toBe('Other')->and($rows[0]->cells[0]['value'])->toBe('other');
});

it('omits formula expressions and result caches and rejects formulas in headers', function (): void {
    $formula = '<c r="A2"><f>1+2</f><v>3</v></c>';
    [, $rows] = parseSyntheticXlsx(Workbook::create(Workbook::HEADER.'<row r="2">'.$formula.'</row>'));
    expect($rows[0]->cells)->toBe([['column' => 1, 'type' => 'formula', 'value' => null]]);
    expect(fn () => parseSyntheticXlsx(Workbook::create('<row r="1"><c r="A1"><f>1+2</f><v>3</v></c></row>')))
        ->toThrow(ParseException::class, ParsingFailure::FormulaHeader->message());
});

it('rejects unsupported workbook structures and enforces ZIP and XML budgets', function (array $parts, ParseLimits $limits, ParsingFailure $failure): void {
    expect(fn () => parseSyntheticXlsx(Workbook::create(overrides: $parts), limits: $limits))
        ->toThrow(ParseException::class, $failure->message());
})->with([
    'path traversal' => [['../unreferenced.xml' => '<empty/>'], new ParseLimits, ParsingFailure::Unsupported],
    'entry count' => [[], new ParseLimits(zipEntries: 3), ParsingFailure::Limit],
    'expanded size' => [[], new ParseLimits(zipBytes: 100), ParsingFailure::Limit],
    'part size' => [[], new ParseLimits(partBytes: 100), ParsingFailure::Limit],
    'ratio' => [['extra.xml' => str_repeat('Q', 30000)], new ParseLimits(zipRatio: 10), ParsingFailure::Limit],
    'DTD' => [['xl/worksheets/sheet1.xml' => '<!DOCTYPE worksheet>'.Workbook::sheet(Workbook::HEADER)], new ParseLimits, ParsingFailure::Unsupported],
    'nesting' => [['xl/worksheets/sheet1.xml' => '<worksheet xmlns="'.Workbook::NS.'">'.str_repeat('<a>', 40).str_repeat('</a>', 40).'</worksheet>'], new ParseLimits, ParsingFailure::Limit],
    'invalid structure in sheet data' => [['xl/worksheets/sheet1.xml' => Workbook::sheet('<unexpected/>')], new ParseLimits, ParsingFailure::Unsupported],
    'malformed worksheet' => [['xl/worksheets/sheet1.xml' => '<worksheet xmlns="'.Workbook::NS.'"><sheetData></worksheet>'], new ParseLimits, ParsingFailure::Malformed],
    'shared string limit' => [[], new ParseLimits(sharedStrings: 1), ParsingFailure::Limit],
    'worksheet dimensions' => [['xl/worksheets/sheet1.xml' => Workbook::sheet('<row r="100001"/>')], new ParseLimits, ParsingFailure::Limit],
    'invalid shared-string index' => [['xl/worksheets/sheet1.xml' => Workbook::sheet(Workbook::HEADER.'<row r="2"><c t="s"><v>99</v></c></row>')], new ParseLimits, ParsingFailure::Malformed],
    'unsupported cell type' => [['xl/worksheets/sheet1.xml' => Workbook::sheet(Workbook::HEADER.'<row r="2"><c t="unknown"><v>14</v></c></row>')], new ParseLimits, ParsingFailure::Unsupported],
    'invalid date system' => [['xl/workbook.xml' => '<workbook xmlns="'.Workbook::NS.'"><workbookPr date1904="unknown"/></workbook>'], new ParseLimits, ParsingFailure::Malformed],
]);

it('rejects ambiguous worksheet cells and workbook date metadata', function (array $overrides): void {
    expect(fn () => parseSyntheticXlsx(Workbook::create(overrides: $overrides)))
        ->toThrow(ParseException::class, ParsingFailure::Malformed->message());
})->with([
    'nested markup in a scalar' => [['xl/worksheets/sheet1.xml' => Workbook::sheet(Workbook::HEADER.'<row r="2"><c r="A2"><v>12<unexpected/>34</v></c></row>')]],
    'duplicate workbook properties' => [['xl/workbook.xml' => '<workbook xmlns="'.Workbook::NS.'" xmlns:r="'.Workbook::REL.'"><workbookPr date1904="0"/><workbookPr date1904="1"/><sheets><sheet name="Ledger" sheetId="1" r:id="rId1"/></sheets></workbook>']],
]);

it('bounds workbook relationship metadata independently of the ZIP entry count', function (): void {
    $relationships = '';
    for ($index = 1; $index <= 9; $index++) {
        $relationships .= '<Relationship Id="rel'.$index.'" Type="'.Workbook::REL.'/worksheet" Target="worksheets/sheet1.xml"/>';
    }
    $workbook = Workbook::create(overrides: [
        'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="'.Workbook::PACKAGE.'">'.$relationships.'</Relationships>',
        'xl/workbook.xml' => '<workbook xmlns="'.Workbook::NS.'" xmlns:r="'.Workbook::REL.'"><sheets><sheet name="Ledger" sheetId="1" r:id="rel1"/></sheets></workbook>',
        'xl/worksheets/sheet1.xml' => Workbook::sheet('<row><c t="inlineStr"><is><t>amount</t></is></c></row><row><c><v>12.34</v></c></row>'),
    ]);

    expect(fn () => parseSyntheticXlsx($workbook, limits: new ParseLimits(zipEntries: 8)))
        ->toThrow(ParseException::class, ParsingFailure::Limit->message());
});

it('rejects external workbook relationship mode in setup inspection and parsing', function (): void {
    $parts = ['xl/_rels/workbook.xml.rels' => '<Relationships xmlns="'.Workbook::PACKAGE.'">'
        .'<Relationship Id="rId1" Type="'.Workbook::REL.'/worksheet" Target="worksheets/sheet1.xml" TargetMode="External"/>'
        .'</Relationships>'];

    $inspection = Workbook::create(overrides: $parts);
    try {
        expect(fn () => (new XlsxParser)->inspect($inspection, new ParseLimits))
            ->toThrow(ParseException::class, ParsingFailure::Unsupported->message());
    } finally {
        fclose($inspection);
    }
    expect(fn () => parseSyntheticXlsx(Workbook::create(overrides: $parts)))
        ->toThrow(ParseException::class, ParsingFailure::Unsupported->message());
});

it('prunes abandoned private parser snapshots without removing held or recent files', function (): void {
    $root = sys_get_temp_dir().'/parser-spool-fixture-'.bin2hex(random_bytes(8));
    config(['ingestion.parser_snapshot_root' => $root]);
    $active = new ParserSpool;
    $recent = new ParserSpool;
    $activePath = stream_get_meta_data($active->stream)['uri'];
    $recentPath = stream_get_meta_data($recent->stream)['uri'];
    $abandoned = $root.'/parse-'.str_repeat('f', 32);
    try {
        touch($activePath, time() - 7200);
        touch($abandoned, time() - 7200);
        ParserSpool::prune();
        expect($activePath)->toBeFile()->and($recentPath)->toBeFile()
            ->and(file_exists($abandoned))->toBeFalse()
            ->and(fileperms($activePath) & 0777)->toBe(0600);
    } finally {
        $recent->close();
        $active->close();
        if (file_exists($abandoned)) {
            unlink($abandoned);
        }
        rmdir($root);
    }
});
