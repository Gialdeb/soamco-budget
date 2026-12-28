<?php

use App\Models\TrackedItem;
use App\Supports\TrackedItemHierarchy;

it('terminates when corrupted data links a parent cycle', function () {
    $items = collect([[1, 2], [2, 1]])->map(fn (array $ids): TrackedItem => (new TrackedItem)->forceFill(['id' => $ids[0], 'parent_id' => $ids[1]]));

    expect(TrackedItemHierarchy::subtreeHeightMap($items))->toHaveKeys([1, 2])
        ->and(TrackedItemHierarchy::descendantMap($items))->toHaveKeys([1, 2]);
});
