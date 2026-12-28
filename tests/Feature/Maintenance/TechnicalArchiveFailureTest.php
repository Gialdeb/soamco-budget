<?php

use App\Models\AutomationRun;
use App\Services\Maintenance\TechnicalArchiveService;
use Illuminate\Support\Facades\DB;

// Declared while test files load, before the service first resolves gzencode().
if (! function_exists('App\Services\Maintenance\gzencode')) {
    eval('namespace App\Services\Maintenance; function gzencode(string $data, int $level = -1): string|false { return ($GLOBALS["g6GzencodeFails"] ?? false) ? false : \gzencode($data, $level); }');
}

function g6Run(int $days): AutomationRun
{
    return AutomationRun::query()->forceCreate([
        'automation_key' => 'g6', 'pipeline' => 'g6', 'status' => 'success', 'trigger_type' => 'scheduled',
        'started_at' => now()->subDays($days), 'finished_at' => now()->subDays($days),
        'created_at' => now()->subDays($days), 'updated_at' => now()->subDays($days),
    ]);
}

function g6Archive(): array
{
    return app(TechnicalArchiveService::class)->archive('automation_runs', 90, 10, 100);
}

it('keeps the original when compression fails', function () {
    $old = g6Run(120);
    g6Run(1);
    $GLOBALS['g6GzencodeFails'] = true;

    try {
        expect(fn () => g6Archive())->toThrow(RuntimeException::class, 'Archive compression failed.');
    } finally {
        unset($GLOBALS['g6GzencodeFails']);
    }

    $this->assertModelExists($old);
    expect(DB::table('technical_archives')->count())->toBe(0);
});

it('keeps the original when an earlier archive holds different content', function () {
    $old = g6Run(120);
    g6Run(1);
    $json = json_encode(['id' => $old->id]);
    DB::table('technical_archives')->insert([
        'source_table' => 'automation_runs', 'source_key' => (string) $old->id, 'original_created_at' => now(), 'archived_at' => now(),
        'payload_version' => 1, 'payload_codec' => 'gzip-base64-json', 'checksum' => hash('sha256', $json), 'payload' => base64_encode(gzencode($json)),
    ]);

    expect(fn () => g6Archive())->toThrow(RuntimeException::class, 'Archive verification failed');
    $this->assertModelExists($old);
});

it('rolls back when the original cannot be deleted', function () {
    $old = g6Run(120);
    g6Run(1);
    DB::statement('CREATE TRIGGER g6_keep_runs BEFORE DELETE ON automation_runs BEGIN SELECT RAISE(IGNORE); END');

    try {
        expect(fn () => g6Archive())->toThrow(RuntimeException::class, 'Original deletion was not completed');
    } finally {
        DB::statement('DROP TRIGGER g6_keep_runs');
    }

    $this->assertModelExists($old);
    expect(DB::table('technical_archives')->count())->toBe(0);
});

it('rejects unreadable archive formats and mismatched identities', function (int $version, array $record, string $message) {
    $json = json_encode($record);
    DB::table('technical_archives')->insert([
        'source_table' => 'automation_runs', 'source_key' => '1', 'original_created_at' => now(), 'archived_at' => now(),
        'payload_version' => $version, 'payload_codec' => 'gzip-base64-json', 'checksum' => hash('sha256', $json), 'payload' => base64_encode(gzencode($json)),
    ]);

    expect(fn () => app(TechnicalArchiveService::class)->retrieve('automation_runs', '1'))->toThrow(RuntimeException::class, $message);
})->with([
    [2, ['id' => 1], 'Unsupported archive payload format.'],
    [1, ['id' => 2], 'Archive source identity mismatch.'],
]);
