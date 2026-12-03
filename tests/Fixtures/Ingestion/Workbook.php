<?php

declare(strict_types=1);

namespace Tests\Fixtures\Ingestion;

use RuntimeException;
use ZipArchive;

final class Workbook
{
    public const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    public const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';

    public const HEADER = '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is><t>amount</t></is></c><c r="C1" t="inlineStr"><is><t>amount</t></is></c><c r="D1" t="inlineStr"><is><t/></is></c></row>';

    public const DATA = '<row r="3"><c r="A3" t="s"><v>1</v></c><c r="B3"><v>0.1000000000000000001</v></c><c r="C3"><v>9007199254740993</v></c><c r="E3"><v>-1.2323000E+13</v></c><c r="F3" s="1"><v>45211.7500</v></c><c r="G3" t="b"><v>1</v></c><c r="H3" t="e"><v>#N/A</v></c><c r="I3"/><c r="J3" t="inlineStr"><is><r><t xml:space="preserve"> ١ </t></r><r><t>café</t></r></is></c><c r="K3"><v/></c></row>';

    /**
     * @param  array<string,string>  $overrides  ZIP package parts
     * @param  array<string,string>  $files  ZIP parts streamed from files
     * @return resource
     */
    public static function create(string $rows = self::HEADER.self::DATA, bool $multiple = false, array $overrides = [], array $files = [])
    {
        $snapshot = tmpfile();
        if ($snapshot === false) {
            throw new RuntimeException('Cannot create a synthetic workbook.');
        }
        $zip = new ZipArchive;
        if ($zip->open(stream_get_meta_data($snapshot)['uri'], ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot open a synthetic workbook.');
        }
        $sheetOne = '<sheet name="Ledger" sheetId="1" r:id="rId1"/>';
        $sheetTwo = $multiple ? '<sheet name="Other" sheetId="2" r:id="rId2"/>' : '';
        $parts = [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>',
            '_rels/.rels' => '<Relationships xmlns="'.self::PACKAGE.'"><Relationship Id="rId1" Type="'.self::REL.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<workbook xmlns="'.self::NS.'" xmlns:r="'.self::REL.'"><workbookPr date1904="1"/><sheets>'.$sheetOne.$sheetTwo.'</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="'.self::PACKAGE.'"><Relationship Id="rId1" Type="'.self::REL.'/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="'.self::REL.'/worksheet" Target="/xl/worksheets/sheet2.xml"/><Relationship Id="rId3" Type="'.self::REL.'/sharedStrings" Target="sharedStrings.xml"/><Relationship Id="rId4" Type="'.self::REL.'/styles" Target="styles.xml"/></Relationships>',
            'xl/sharedStrings.xml' => '<sst xmlns="'.self::NS.'" count="2" uniqueCount="2"><si><t>reference</t></si><si><r><t>0001</t></r><r><t>X</t></r></si></sst>',
            'xl/styles.xml' => '<styleSheet xmlns="'.self::NS.'"><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="14" applyNumberFormat="1"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => self::sheet($rows),
            'xl/worksheets/sheet2.xml' => self::sheet(self::HEADER.'<row r="2"><c r="A2" t="inlineStr"><is><t>other</t></is></c></row>'),
        ];

        foreach ($overrides + $parts as $name => $contents) {
            if (! isset($files[$name])) {
                $zip->addFromString($name, $contents);
            }
        }
        foreach ($files as $name => $path) {
            $zip->addFile($path, $name);
        }
        if (! $zip->close()) {
            throw new RuntimeException('Cannot finish a synthetic workbook.');
        }
        // libzip replaces the inode when it closes the archive.
        $result = fopen(stream_get_meta_data($snapshot)['uri'], 'rb');
        if ($result === false) {
            throw new RuntimeException('Cannot read the synthetic archive.');
        }
        $copy = tmpfile();
        if ($copy === false) {
            throw new RuntimeException('Cannot copy the synthetic archive.');
        }
        stream_copy_to_stream($result, $copy);
        rewind($copy);
        fclose($result);
        fclose($snapshot);

        return $copy;
    }

    public static function sheet(string $rows): string
    {
        return '<worksheet xmlns="'.self::NS.'"><sheetData>'.$rows.'</sheetData></worksheet>';
    }
}
