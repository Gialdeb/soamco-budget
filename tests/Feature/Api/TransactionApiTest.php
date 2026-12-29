<?php

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function expenseCategory(User $user): Category
{
    return Category::query()->create([
        'user_id' => $user->id, 'name' => 'Spesa', 'slug' => 'spesa',
        'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true,
    ]);
}

it('records, reads, searches, deletes and restores a transaction', function () {
    $this->travelTo(now()->setDate(2026, 6, 15));
    $user = User::factory()->create();
    $headers = managerHeaders($user);
    $stranger = managerHeaders(User::factory()->create());
    $account = createTestAccount($user, ['opening_balance' => 1000]);
    $user->years()->create(['year' => 2026]);
    $category = expenseCategory($user);
    $period = ['year' => 2026, 'month' => 6];
    $payload = [
        'transaction_day' => 10, 'type_key' => 'expense', 'account_uuid' => $account->uuid,
        'category_uuid' => $category->uuid, 'amount' => 25.5, 'description' => 'Panetteria',
    ];

    $this->postJson(route('api.v1.transactions.store', $period), [...$payload, 'amount' => 0], $headers)
        ->assertJsonValidationErrors('amount');
    $this->postJson(route('api.v1.transactions.store', $period), $payload, $headers)->assertSuccessful();
    $transaction = Transaction::query()->where('description', 'Panetteria')->firstOrFail();

    $this->getJson(route('api.v1.transactions.show', $period), $headers)
        ->assertSuccessful()
        ->assertJsonPath('transactions.0.uuid', $transaction->uuid)
        ->assertJsonStructure(['summary_cards', 'editor' => ['accounts', 'categories', 'tracked_items']]);

    $this->getJson(route('api.v1.transactions.index'), $headers)
        ->assertSuccessful()
        ->assertJsonPath('period.month', 6);

    $this->getJson(route('api.v1.entry-search', ['q' => 'Panett', 'across_months' => 1]), $headers)
        ->assertSuccessful()
        ->assertJsonPath('groups.0.items.0.id', $transaction->uuid);

    $this->patchJson(route('api.v1.transactions.update', [...$period, 'transaction' => $transaction->uuid]), [...$payload, 'amount' => 30], $headers)
        ->assertSuccessful();
    expect((float) $transaction->refresh()->amount)->toBe(30.0);

    $this->deleteJson(route('api.v1.transactions.destroy', [...$period, 'transaction' => $transaction->uuid]), [], $headers)->assertSuccessful();
    expect($transaction->refresh()->trashed())->toBeTrue();
    $this->patchJson(route('api.v1.transactions.restore', [...$period, 'transactionUuid' => $transaction->uuid]), [], $headers)->assertSuccessful();
    expect($transaction->refresh()->trashed())->toBeFalse();

    $this->getJson(route('api.v1.transactions.show', ['year' => 1999, 'month' => 1]), $headers)->assertNotFound();

    app('auth')->forgetGuards();
    $this->deleteJson(route('api.v1.transactions.destroy', [...$period, 'transaction' => $transaction->uuid]), [], $stranger)->assertNotFound();
});

it('uploads, reads and archives an import', function () {
    config(['features.imports.enabled' => true]);
    Storage::fake('local');
    $user = User::factory()->create();
    $headers = managerHeaders($user);
    $account = createTestAccount($user);
    $user->years()->create(['year' => now()->year]);

    $formatUuid = $this->getJson(route('api.v1.imports.index'), $headers)
        ->assertSuccessful()
        ->json('options.formats.0.uuid');

    $this->post(route('api.v1.imports.store'), [], $headers)->assertJsonValidationErrors('file');

    $csv = "Conto;Data;Tipo;Importo;Dettaglio;Categoria\n{$account->name};10/01/".now()->year.";Spesa;12,50;Pane;Sconosciuta\n";
    $location = $this->post(route('api.v1.imports.store'), [
        'import_format_uuid' => $formatUuid,
        'account_uuid' => $account->uuid,
        'file' => UploadedFile::fake()->createWithContent('movimenti.csv', $csv),
    ], $headers)->assertSuccessful()->json('location');
    $uuid = basename((string) $location);

    $this->getJson(route('api.v1.imports.show', $uuid), $headers)
        ->assertSuccessful()
        ->assertJsonPath('importDetail.uuid', $uuid)
        ->assertJsonStructure(['rows', 'categories', 'destination_accounts']);
    $this->postJson(route('api.v1.imports.archive', $uuid), [], $headers)->assertSuccessful();
    $this->postJson(route('api.v1.imports.restore', $uuid), [], $headers)->assertSuccessful();

    config(['features.imports.enabled' => false]);
    $this->getJson(route('api.v1.imports.index'), $headers)->assertNotFound();
});
