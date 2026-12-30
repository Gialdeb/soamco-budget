<?php

use App\Enums\CategoryDirectionTypeEnum;
use App\Enums\CategoryGroupTypeEnum;
use App\Models\Category;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

test('the app is given the accounts and categories the search can be narrowed to', function () {
    $user = User::factory()->create();
    $account = createTestAccount($user, ['name' => 'Main']);
    $category = Category::query()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'name' => 'Utilities',
        'slug' => 'utilities',
        'direction_type' => CategoryDirectionTypeEnum::EXPENSE->value,
        'group_type' => CategoryGroupTypeEnum::EXPENSE->value,
        'is_active' => true,
        'is_selectable' => true,
    ]);
    Sanctum::actingAs($user);

    $this->getJson(route('api.v1.entry-search.options'))
        ->assertOk()
        ->assertJsonPath('account_options.0.value', $account->uuid)
        ->assertJsonPath('account_options.0.label', 'Main')
        ->assertJsonPath('category_options.0.value', $category->uuid)
        ->assertJsonPath('category_options.0.full_path', 'Utilities');
});
