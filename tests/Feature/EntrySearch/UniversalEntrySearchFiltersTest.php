<?php

use App\Models\Category;
use App\Models\RecurringEntry;
use App\Models\TrackedItem;
use App\Models\User;
use App\Services\Search\UniversalEntrySearchService;

beforeEach(function () {
    $this->travelTo('2026-05-14 10:00:00');
    $this->actor = User::factory()->create();
    $this->account = userAccount($this->actor, ['name' => 'Main']);
    $this->category = Category::create(['user_id' => $this->actor->id, 'name' => 'Food', 'slug' => 'food', 'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true]);
    $this->item = TrackedItem::create(['user_id' => $this->actor->id, 'name' => 'Grocer', 'slug' => 'grocer', 'is_active' => true]);
});

function g7Search(User $user, array $filters): array
{
    return collect(app(UniversalEntrySearchService::class)->search($user, $filters)['groups'])->flatMap(fn (array $group): array => $group['items'])->all();
}

function g7Plan(object $test, array $attributes = []): RecurringEntry
{
    return RecurringEntry::create(['user_id' => $test->actor->id, 'account_id' => $test->account->id, 'title' => 'Plan', 'direction' => 'expense', 'currency' => 'EUR', 'entry_type' => 'recurring', 'status' => 'active', 'start_date' => '2026-05-01', 'recurrence_type' => 'monthly', 'expected_amount' => 50, ...$attributes]);
}

test('a user without accounts gets no transaction results', function () {
    expect(g7Search(User::factory()->create(), ['q' => 'anything']))->toBe([]);
});

test('transaction titles fall back from the description to reference code category account and a label', function (array $attributes, string $expected) {
    userTransaction($this->actor, $this->account, ['description' => null, 'category_id' => null, ...array_map(fn ($value) => match ($value) {
        'item' => $this->item->id, 'category' => $this->category->id, default => $value,
    }, $attributes)]);

    expect(g7Search($this->actor, ['amount_min' => 1])[0]['title'])->toBe($expected);
})->with([
    'reference' => [['tracked_item_id' => 'item'], 'Grocer'],
    'reference code' => [['reference_code' => 'RC-1'], 'RC-1'],
    'category' => [['category_id' => 'category'], 'Food'],
    'account' => [[], 'Main'],
]);

test('an entry without any descriptive data is labelled as a transaction', function () {
    $this->account->update(['name' => '']);
    userTransaction($this->actor, $this->account, ['description' => null]);

    expect(g7Search($this->actor, ['amount_min' => 1])[0])->toMatchArray(['title' => __('transactions.title'), 'subtitle' => null]);
});

test('filters narrow transactions and recurring entries identically', function (array $filters) {
    $match = userTransaction($this->actor, $this->account, ['category_id' => $this->category->id, 'tracked_item_id' => $this->item->id, 'notes' => 'n', 'amount' => '50.00', 'description' => 'hit']);
    userTransaction($this->actor, userAccount($this->actor), ['direction' => 'income', 'amount' => '500.00', 'description' => 'miss']);
    $plan = g7Plan($this, ['category_id' => $this->category->id, 'tracked_item_id' => $this->item->id, 'notes' => 'n']);
    g7Plan($this, ['account_id' => userAccount($this->actor)->id, 'direction' => 'income', 'expected_amount' => 500]);

    $filters = array_map(fn ($value) => match ($value) {
        'account' => $this->account->uuid, 'category' => $this->category->uuid, default => $value,
    }, $filters);

    expect(collect(g7Search($this->actor, $filters))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$match->uuid, $plan->uuid])->sort()->values()->all());
})->with([
    'account' => [['account_uuid' => 'account']],
    'category' => [['category_uuid' => 'category']],
    'direction' => [['direction' => 'expense']],
    'maximum amount' => [['amount_max' => '100']],
    'notes' => [['with_notes' => true]],
    'reference' => [['with_reference' => true]],
]);

test('recurring results use the total amount when there is no expected amount and filter by status', function () {
    $paused = g7Plan($this, ['status' => 'paused', 'expected_amount' => null, 'total_amount' => 900]);
    g7Plan($this);

    $items = g7Search($this->actor, ['scope' => 'recurring', 'recurring_status' => 'paused', 'amount_min' => 800]);

    expect($items)->toHaveCount(1)->and($items[0])->toMatchArray(['id' => $paused->uuid, 'amount' => 900.0]);
});
