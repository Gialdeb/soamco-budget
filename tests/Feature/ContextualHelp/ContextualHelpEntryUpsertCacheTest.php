<?php

use App\Models\ContextualHelpEntry;
use App\Services\ContextualHelp\ContextualHelpEntryUpsertService;
use App\Support\ContextualHelp\ContextualHelpCache;

it('drops the cached payload of the previous page key when an entry moves', function () {
    $cache = app(ContextualHelpCache::class);
    $entry = ContextualHelpEntry::factory()->create(['page_key' => 'old.page']);
    $cache->remember('old.page', 'it', fn (): array => ['title' => 'stale']);

    app(ContextualHelpEntryUpsertService::class)->upsert($entry, [
        'page_key' => 'new.page',
        'knowledge_article_id' => null,
        'sort_order' => 1,
        'is_published' => true,
        'translations' => [['locale' => 'it', 'title' => 'Titolo', 'body' => 'Testo']],
    ]);

    expect($cache->remember('old.page', 'it', fn (): array => ['title' => 'fresh']))->toBe(['title' => 'fresh']);
});
