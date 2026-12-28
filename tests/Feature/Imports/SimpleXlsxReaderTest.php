<?php

use App\Supports\Imports\SimpleXlsxReader;

/** @param array<string, string> $files */
function g8Xlsx(array $files): string
{
    $path = tempnam(sys_get_temp_dir(), 'g8-xlsx-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $contents) {
        $zip->addFromString($name, $contents);
    }
    $zip->close();

    return $path;
}

function g8Sheet(string $value = 'first'): string
{
    return '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        .'<row r="1"><c r="A1" t="inlineStr"><is><t>Name</t></is></c></row>'
        .'<row r="2"><c r="A2" t="inlineStr"><is><t>'.$value.'</t></is></c></row>'
        .'</sheetData></worksheet>';
}

function g8Workbook(string $sheets): string
{
    return '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheets.'</sheets></workbook>';
}

function g8Relationships(string $items): string
{
    return '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$items.'</Relationships>';
}

it('rejects files that are not readable workbooks', function () {
    $path = tempnam(sys_get_temp_dir(), 'g8-bad-');
    file_put_contents($path, 'not a zip');
    $reader = new SimpleXlsxReader;

    expect(fn () => $reader->readFirstSheet($path))->toThrow(RuntimeException::class, __('imports.validation.file_unreadable'))
        ->and(fn () => $reader->readFirstSheet(g8Xlsx(['other.xml' => '<a/>'])))->toThrow(RuntimeException::class, __('imports.validation.xlsx_missing_movements_sheet'))
        ->and(fn () => $reader->readFirstSheet(g8Xlsx(['xl/worksheets/sheet1.xml' => '<broken'])))->toThrow(RuntimeException::class, __('imports.validation.file_unreadable'));
});

it('falls back to the first sheet when the named sheet cannot be resolved', function (array $files) {
    $path = g8Xlsx(['xl/worksheets/sheet1.xml' => g8Sheet(), ...$files]);

    $result = (new SimpleXlsxReader)->readFirstSheet($path, sheetName: 'Movements');

    expect(array_values($result['records']))->toBe([['Name' => 'first']]);
})->with([
    'no workbook' => [[]],
    'broken workbook' => [['xl/workbook.xml' => '<broken', 'xl/_rels/workbook.xml.rels' => '<broken']],
    'unknown sheet' => [['xl/workbook.xml' => g8Workbook('<sheet name="Other"/>'), 'xl/_rels/workbook.xml.rels' => g8Relationships('')]],
    'no relationship id' => [['xl/workbook.xml' => g8Workbook('<sheet name="Movements"/>'), 'xl/_rels/workbook.xml.rels' => g8Relationships('')]],
    'dangling relationship' => [['xl/workbook.xml' => g8Workbook('<sheet name="Movements" r:id="rId9"/>'), 'xl/_rels/workbook.xml.rels' => g8Relationships('')]],
]);

it('follows the workbook relationship to the named sheet', function (string $target) {
    $path = g8Xlsx([
        'xl/workbook.xml' => g8Workbook('<sheet name="Movements" r:id="rId2"/>'),
        'xl/_rels/workbook.xml.rels' => g8Relationships('<Relationship Id="rId2" Target="'.$target.'"/>'),
        'xl/worksheets/sheet1.xml' => g8Sheet(),
        'xl/worksheets/sheet2.xml' => g8Sheet('second'),
    ]);

    $result = (new SimpleXlsxReader)->readFirstSheet($path, sheetName: 'Movements');

    expect(array_values($result['records']))->toBe([['Name' => 'second']]);
})->with(['/xl/worksheets/sheet2.xml', 'worksheets/sheet2.xml']);

it('converts only real excel dates and tolerates damaged shared strings and styles', function () {
    $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        .'<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c><c r="B1" t="inlineStr"><is><t>b</t></is></c><c r="C1" t="inlineStr"><is><t>c</t></is></c><c r="D1" t="inlineStr"><is><t>d</t></is></c><c r="E1" t="inlineStr"><is><t>e</t></is></c><c r="F1" t="inlineStr"><is><t>f</t></is></c><c r="G1" t="inlineStr"><is><t>g</t></is></c></row>'
        .'<row r="2"><c r="A2" s="0"><v>46091</v></c><c r="B2" s="0"><v>text</v></c><c r="C2" s="0"><v>0</v></c><c r="D2" s="0"><v>0.5</v></c><c r="E2" s="0"/><c r="F2" t="s"><v>0</v></c><c r="G2" t="inlineStr"/></row>'
        .'</sheetData></worksheet>';
    $styles = '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts><numFmt numFmtId="170" formatCode="dd/mm/yyyy"/></numFmts><cellXfs><xf numFmtId="170"/></cellXfs></styleSheet>';
    $reader = new SimpleXlsxReader;

    $result = $reader->readFirstSheet(g8Xlsx(['xl/worksheets/sheet1.xml' => $sheet, 'xl/styles.xml' => $styles, 'xl/sharedStrings.xml' => '<broken']));
    expect(array_values($result['records'])[0])
        ->toBe(['a' => '10/03/2026', 'b' => 'text', 'c' => '0', 'd' => '0.5', 'e' => null, 'f' => null, 'g' => null]);

    $unstyled = $reader->readFirstSheet(g8Xlsx(['xl/worksheets/sheet1.xml' => $sheet, 'xl/styles.xml' => '<broken']));
    expect(array_values($unstyled['records'])[0]['a'])->toBe('46091');
});
