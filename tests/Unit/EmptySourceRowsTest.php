<?php

declare(strict_types=1);

use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Ingestion\Parsing\ParseException;
use App\Modules\Ingestion\Parsing\ParseLimits;
use App\Modules\Ingestion\Parsing\ParserProfile;
use App\Modules\Ingestion\Parsing\SourceParsers;
use App\Modules\Ingestion\Parsing\SourceRecord;
use Tests\Fixtures\Ingestion\Workbook;
use Tests\TestCase;

uses(TestCase::class);

/** @param string|resource $source @return array{list<SourceRecord>,array<string,mixed>} */
function parseWithBlankRowPolicy(ImportFileFormat $format, mixed $source, int $version = ParserProfile::VERSION, ?ParseLimits $limits = null): array
{
    $stream = is_string($source) ? tmpfile() : $source;
    if (is_string($source)) {
        fwrite($stream, $source);
    }
    rewind($stream);
    $rows = [];
    try {
        $profile = ParserProfile::make($format, $format === ImportFileFormat::Csv ? ['header' => 1, 'delimiter' => ','] : ['header' => 1], $version);
        $metadata = (new SourceParsers)->forFormat($format)->parse($stream, $profile, $limits ?? new ParseLimits,
            static function (SourceRecord $record) use (&$rows): void {
                $rows[] = $record;
            });

        return [$rows, $metadata];
    } finally {
        fclose($stream);
    }
}

it('skips only absent CSV fields and keeps record positions, quoted empties and exact text', function (): void {
    $source = "id,amount,extra\n00001,-0,\n\n,,\n,0,\n,,unmapped\n , ,\n\"\"\n,\"\",\n,,\n\n";
    [$rows, $meta] = parseWithBlankRowPolicy(ImportFileFormat::Csv, $source);
    expect(array_column($rows, 'position'))->toBe([2, 5, 6, 7, 8, 9])
        ->and(array_column($rows, 'firstLine'))->toBe([2, 5, 6, 7, 8, 9])
        ->and(array_column($rows[0]->cells, 'value'))->toBe(['00001', '-0', ''])
        ->and($rows[1]->cells[1]['value'])->toBe('0')
        ->and($rows[2]->cells[2]['value'])->toBe('unmapped')
        ->and($rows[3]->cells[0]['value'])->toBe(' ')
        ->and($rows[4]->cells[0]['value'])->toBe('')
        ->and($meta['record_count'])->toBe(6)->and($meta['data_records_scanned'])->toBe(10)
        ->and($meta['blank_records'])->toBe(4)->and($meta['blank_position_sample'])->toBe([3, 4, 10, 11]);

    [$legacy, $legacyMeta] = parseWithBlankRowPolicy(ImportFileFormat::Csv, $source, ParserProfile::LEGACY_VERSION);
    expect(array_column($legacy, 'position'))->toBe([2, 4, 5, 6, 7, 8, 9, 10])
        ->and($legacyMeta)->not->toHaveKeys(['data_records_scanned', 'blank_position_sample']);
});

it('skips only physically absent workbook values and retains explicitly stored content', function (): void {
    $xml = Workbook::HEADER
        .'<row r="2"><c r="A2"><v>0</v></c><c r="B2"><v>-0</v></c></row>'
        .'<row r="3" ht="14" customHeight="1"><c r="A3" s="1"/><c r="B3" s="1"/><c r="C3" s="1"/><c r="D3" s="1"/></row>'
        .'<row r="4"><c r="D4" t="s"><v>1</v></c></row>'
        .'<row r="6"><c r="A6"><f>0</f></c></row>'
        .'<row r="7"><c r="A7" t="e"><v>#N/A</v></c></row>'
        .'<row r="8"><c r="A8" t="b"><v>0</v></c></row>'
        .'<row r="9"><c r="A9" t="inlineStr"><is><t xml:space="preserve"> </t></is></c></row>'
        .'<row r="10"><c r="A10" t="inlineStr"><is><t/></is></c></row>'
        .'<row r="11"><c r="A11" t="str"><v/></c></row>'
        .'<row r="12"/><row r="13"><c r="A13" s="1"/></row>';
    [$rows, $meta] = parseWithBlankRowPolicy(ImportFileFormat::Xlsx, Workbook::create($xml));
    expect(array_column($rows, 'position'))->toBe([2, 4, 6, 7, 8, 9, 10, 11])
        ->and(array_column($rows[0]->cells, 'value'))->toBe(['0', '-0'])
        ->and(array_map(static fn (SourceRecord $row): array => [$row->cells[0]['type'], $row->cells[0]['value']], array_slice($rows, 1)))
        ->toBe([['shared_string', '0001X'], ['formula', null], ['error', '#N/A'], ['boolean', '0'],
            ['inline_string', ' '], ['inline_string', ''], ['empty', '']])
        ->and($meta['blank_position_sample'])->toBe([3, 12, 13])
        ->and($meta['data_records_scanned'])->toBe(11)
        ->and($meta['record_count'])->toBe(8);
    [$legacy] = parseWithBlankRowPolicy(ImportFileFormat::Xlsx, Workbook::create($xml), ParserProfile::LEGACY_VERSION);
    expect(array_column($legacy, 'position'))->toBe([2, 3, 4, 6, 7, 8, 9, 10, 11, 13]);
});

it('bounds blank samples and applies physical row limits to skipped records', function (): void {
    $xml = Workbook::HEADER;
    for ($i = 2; $i <= 2000; $i++) {
        $xml .= '<row r="'.$i.'"><c r="A'.$i.'" s="1"/></row>';
    }
    $max = '<row r="100000"><c r="A100000" s="1"/></row>';
    [$rows, $metadata] = parseWithBlankRowPolicy(ImportFileFormat::Xlsx, Workbook::create($xml.$max));
    expect($rows)->toBe([])
        ->and($metadata['warnings']['empty_data'])->toBe(1)
        ->and($metadata['data_records_scanned'])->toBe(2000)
        ->and($metadata['blank_records'])->toBe(2000)
        ->and($metadata['blank_position_sample'])->toBe(range(2, 11));
    expect(fn () => parseWithBlankRowPolicy(ImportFileFormat::Xlsx,
        Workbook::create($xml.'<row r="100001"><c r="A100001" s="1"/></row>')))
        ->toThrow(ParseException::class, ParsingFailure::Limit->message());

    [$rows, $metadata] = parseWithBlankRowPolicy(ImportFileFormat::Csv, "a,b\n,\n\n", limits: new ParseLimits(records: 3));
    expect($rows)->toBe([])->and($metadata['blank_position_sample'])->toBe([2, 3]);
    expect(fn () => parseWithBlankRowPolicy(ImportFileFormat::Csv, "a,b\n,\n\n,\n", limits: new ParseLimits(records: 3)))
        ->toThrow(ParseException::class, ParsingFailure::Limit->message());
});
