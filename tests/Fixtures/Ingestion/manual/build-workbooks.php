<?php

declare(strict_types=1);

use Tests\Fixtures\Ingestion\Workbook;

require dirname(__DIR__, 4).'/vendor/autoload.php';

$header = '<row r="1"><c r="A1" t="inlineStr"><is><t>posted_on</t></is></c><c r="B1" t="inlineStr"><is><t>amount</t></is></c>'
    .'<c r="C1" t="inlineStr"><is><t>currency</t></is></c><c r="D1" t="inlineStr"><is><t>fee</t></is></c></row>';
$posted = '<c r="A2" t="inlineStr"><is><t>2026-02-14</t></is></c>';
$currency = '<c r="C2" t="inlineStr"><is><t>USD</t></is></c>';
$normal = $header.'<row r="2">'.$posted.'<c r="B2"><v>0.1000000000000000001</v></c>'.$currency.'<c r="D2"><v>0.02</v></c></row>';
$formula = $header.'<row r="2">'.$posted.'<c r="B2"><f>1+2</f><v>3</v></c>'.$currency.'<c r="D2"><f>1+1</f><v>2</v></c></row>'
    .str_replace(['r="A2"', 'r="C2"'], ['r="A3"', 'r="C3"'], '<row r="3">'.$posted.'<c r="B3"><v>7.90</v></c>'.$currency.'<c r="D3"><f>1+1</f><v>2</v></c></row>');

foreach (['multiple-worksheets.xlsx' => Workbook::create($normal, multiple: true), 'formula-markers.xlsx' => Workbook::create($formula)] as $name => $input) {
    $output = fopen(__DIR__.'/'.$name, 'wb');
    if ($output === false || stream_copy_to_stream($input, $output) === false) {
        throw new RuntimeException('Unable to write the synthetic QA workbook.');
    }
    fclose($output);
    fclose($input);
}
