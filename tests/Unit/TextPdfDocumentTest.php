<?php

use App\Services\Pdf\TextPdfDocument;
use Tests\TestCase;

uses(TestCase::class);

/** @return list<string> */
function g6Pages(string $pdf): array
{
    preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $matches);

    return $matches[1];
}

it('writes titles, subtitles and wrapped placeholders', function () {
    $document = new TextPdfDocument;
    $document->title('Report (2026)');
    $document->subtitle('Annual');
    $document->keyValue('Empty', '   ');
    $pdf = $document->output();

    expect($pdf)->toStartWith('%PDF-1.4')->toContain('22 Tf', '(Report \(2026\)) Tj', '(Annual) Tj', '(-) Tj', '/Count 1');
});

it('moves a metric grid that does not fit onto the next page', function () {
    $document = new TextPdfDocument;
    $document->space(740);
    $document->metricGrid([['label' => 'Income', 'value' => '10']]);
    $pages = g6Pages($document->output());

    preg_match('/([\d.]+) Td \(Income\)/', $pages[array_key_last($pages)], $label);
    expect((float) $label[1])->toBeGreaterThan(700);
});

it('flows a long metric grid across pages without leaving the sheet', function () {
    $document = new TextPdfDocument;
    $document->metricGrid(array_map(fn (int $n): array => ['label' => 'L'.$n, 'value' => (string) $n], range(1, 80)));
    $document->text('after the grid');
    $pages = g6Pages($document->output());

    preg_match_all('/([\d.]+) Td \(L\d+\)/', implode("\n", $pages), $positions);
    expect(count($pages))->toBeGreaterThan(1)
        ->and($positions[1])->toHaveCount(80)
        ->and(min(array_map('floatval', $positions[1])))->toBeGreaterThan(48);
});

it('shrinks oversized tables and truncates long panel text', function () {
    $document = new TextPdfDocument;
    $document->table(['A', 'B'], [['1', '2']], [600, 600]);
    $document->summaryPanel(str_repeat('very long account name ', 10), 'May', '3', [], ['title' => 'T', 'subtitle' => 'S', 'movements' => 'rows', 'account' => 'Account', 'period' => 'Period']);
    $pdf = $document->output();

    preg_match('/([\d.]+) [\d.]+ Td \(B\)/', $pdf, $secondColumn);
    expect((float) $secondColumn[1])->toBeLessThan(400)
        ->and($pdf)->toContain('...) Tj');
});

it('omits a trailing page that has nothing on it', function () {
    expect((new TextPdfDocument)->output())->toContain('/Count 0');
});
