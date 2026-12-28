<?php

use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Models\UserYear;
use App\Services\BudgetPlanningService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->user = User::factory()->create();
    UserYear::query()->create(['user_id' => $this->user->id, 'year' => 2026, 'is_closed' => false]);
});

function g4Category(User $user, string $name, string $group = 'expense', array $attributes = []): Category
{
    return Category::query()->create([
        'user_id' => $user->id, 'name' => $name, 'slug' => str($name)->slug(), 'direction_type' => $group === 'income' ? 'income' : 'expense',
        'group_type' => $group, 'is_active' => true, 'is_selectable' => true, ...$attributes,
    ]);
}

test('tax and investment categories get their own planning sections', function () {
    g4Category($this->user, 'Imposte', 'tax');
    g4Category($this->user, 'Azioni', 'investment');

    $sections = collect(app(BudgetPlanningService::class)->build($this->user, 2026)['sections'])->keyBy('key');

    expect($sections->keys()->all())->toBe(['tax', 'investment'])
        ->and($sections['tax']['label'])->toBe(__('app.enums.category_groups.tax'))
        ->and($sections['tax']['description'])->toBe(__('planning.sections.tax'))
        ->and($sections['investment']['label'])->toBe(__('app.enums.category_groups.investment'))
        ->and($sections['investment']['description'])->toBe(__('planning.sections.investment'));
});

test('a closed year is flagged with its explanation', function () {
    UserYear::query()->where('user_id', $this->user->id)->update(['is_closed' => true]);

    $meta = app(BudgetPlanningService::class)->build($this->user, 2026)['meta'];

    expect($meta['year_is_closed'])->toBeTrue()
        ->and($meta['closed_year_message'])->toBe(__('settings.years.closed_for_editing', ['year' => 2026]));
});

test('budgets can only be set on leaf categories and a zero amount clears the cell', function () {
    $parent = g4Category($this->user, 'Casa');
    $leaf = g4Category($this->user, 'Affitto', 'expense', ['parent_id' => $parent->id]);
    $service = app(BudgetPlanningService::class);
    $cell = fn (Category $category, float $amount) => $service->updateCell($this->user, ['category_id' => $category->id, 'year' => 2026, 'month' => 3, 'amount' => $amount]);

    expect(fn () => $cell($parent, 10))->toThrow(ValidationException::class, __('planning.validation.leaf_only'));
    $cell($leaf, 10);
    expect(Budget::query()->count())->toBe(1);
    $cell($leaf, 0);
    expect(Budget::query()->count())->toBe(0);
});

test('copying a year without budgets is refused', function () {
    app(BudgetPlanningService::class)->copyPreviousYear($this->user, 2026);
})->throws(ValidationException::class);

test('a category deleted while its year is being copied is skipped', function () {
    $category = g4Category($this->user, 'Spesa');
    Budget::query()->create(['user_id' => $this->user->id, 'category_id' => $category->id, 'year' => 2025, 'month' => 1, 'amount' => 5, 'budget_type' => 'limit']);
    $deleted = false;
    DB::listen(function (QueryExecuted $query) use ($category, &$deleted): void {
        if (! $deleted && str_contains($query->sql, 'inner join "categories"')) {
            $deleted = true;
            DB::table('budgets')->where('category_id', $category->id)->delete();
            DB::table('categories')->where('id', $category->id)->delete();
        }
    });

    app(BudgetPlanningService::class)->copyPreviousYear($this->user, 2026);

    expect(Budget::query()->where('year', 2026)->count())->toBe(0);
});

test('the budget planning data endpoint answers with json for the requested year', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('budget-planning.data', ['year' => 2025]))
        ->assertOk()
        ->assertJsonPath('filters.year', 2025);
});

test('a non numeric budget amount is rejected instead of clearing the cell', function () {
    $leaf = g4Category($this->user, 'Affitto');
    Budget::query()->create(['user_id' => $this->user->id, 'category_id' => $leaf->id, 'year' => 2026, 'month' => 3, 'amount' => 50, 'budget_type' => 'limit']);

    $this->actingAs($this->user)
        ->patchJson(route('budget-planning.update-cell'), ['year' => 2026, 'month' => 3, 'category_uuid' => $leaf->uuid, 'amount' => 'abc'])
        ->assertJsonValidationErrors('amount');

    expect((float) Budget::query()->sole()->amount)->toBe(50.0);
});
