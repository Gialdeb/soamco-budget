<?php

use App\Enums\CreditDebtTypeEnum;
use App\Models\Category;
use App\Models\CreditDebtItem;
use App\Models\TrackedItem;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

test('a position submitted with a category uuid is linked to that category', function () {
    $this->withoutMiddleware(PreventRequestForgery::class);
    config(['features.credits_debts.enabled' => true]);
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $account = createTestAccount($user);
    $category = Category::create(['user_id' => $user->id, 'name' => 'Prestiti', 'slug' => 'loans', 'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true]);
    $reference = TrackedItem::create(['user_id' => $user->id, 'name' => 'Riferimento', 'slug' => 'reference', 'is_active' => true]);

    $this->actingAs($user)->post(route('credits-debts.store'), [
        'type' => CreditDebtTypeEnum::DEBIT->value, 'description' => 'Prestito', 'total_amount' => '100.00', 'currency_code' => 'EUR', 'reference_uuid' => $reference->uuid, 'account_uuid' => $account->uuid, 'category_uuid' => $category->uuid,
    ])->assertSessionHasNoErrors();

    expect(CreditDebtItem::sole()->category_id)->toBe($category->id);
});

test('updating a position with only a category uuid moves it to that category', function () {
    $this->withoutMiddleware(PreventRequestForgery::class);
    config(['features.credits_debts.enabled' => true]);
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $account = createTestAccount($user);
    $item = CreditDebtItem::factory()->forAccount($account)->create(['total_amount' => '100.00']);
    $category = Category::create(['user_id' => $user->id, 'name' => 'Altra', 'slug' => 'other', 'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true]);

    $this->actingAs($user)->put(route('credits-debts.update', $item), [
        'type' => $item->type->value, 'description' => 'Aggiornata', 'total_amount' => '100.00', 'currency_code' => $item->currency_code, 'account_uuid' => $account->uuid, 'category_uuid' => $category->uuid,
    ])->assertSessionHasNoErrors();

    expect($item->fresh()->category_id)->toBe($category->id);
});
