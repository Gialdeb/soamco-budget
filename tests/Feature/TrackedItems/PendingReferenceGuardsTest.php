<?php

use App\Models\AccountMembership;
use App\Models\Category;
use App\Models\TrackedItem;
use App\Models\User;
use App\Models\UserYear;
use App\Services\TrackedItems\PendingReferenceLogoService;
use App\Services\TrackedItems\PendingTrackedItemService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->withoutMiddleware(PreventRequestForgery::class);
    $this->actor = User::factory()->create();
    UserYear::create(['user_id' => $this->actor->id, 'year' => 2026, 'is_closed' => false]);
    $this->account = createTestAccount($this->actor);
    $this->category = Category::create(['user_id' => $this->actor->id, 'name' => 'Istruzione', 'slug' => 'education', 'direction_type' => 'expense', 'group_type' => 'expense', 'is_active' => true, 'is_selectable' => true]);
    $this->actingAs($this->actor);
});

function g7Draft(object $test): string
{
    return $test->postJson(route('transactions.tracked-items.store'), ['account_uuid' => $test->account->uuid, 'category_uuid' => $test->category->uuid, 'type_key' => 'expense', 'draft' => true, 'name' => 'Speak Up'])->assertOk()->json('item.value');
}

function g7MaterializeError(object $test, string $token, string $field = 'tracked_item_uuid'): ?string
{
    try {
        app(PendingTrackedItemService::class)->materialize($test->actor, $token, $field, ['account_uuid' => $test->account->uuid, 'category_uuid' => $test->category->uuid]);
    } catch (ValidationException $exception) {
        return collect($exception->errors())->flatten()->first();
    }

    return null;
}

test('a draft cannot be materialized as a counterparty', function () {
    expect(g7MaterializeError($this, g7Draft($this), 'counterparty_uuid'))->not->toBeNull()
        ->and(TrackedItem::count())->toBe(0);
});

test('a draft is rejected once the account catalog becomes shared', function () {
    $token = g7Draft($this);
    AccountMembership::query()->create(['uuid' => (string) Str::uuid(), 'account_id' => $this->account->id, 'user_id' => User::factory()->create()->id, 'role' => 'editor', 'status' => 'active', 'source' => 'direct', 'granted_by_user_id' => $this->actor->id, 'joined_at' => now()]);

    expect(g7MaterializeError($this, $token))->not->toBeNull()
        ->and(TrackedItem::count())->toBe(0);
});

test('a draft is rejected when its name became ambiguous', function () {
    $token = g7Draft($this);
    foreach (['speak-up', 'speak-up-2'] as $slug) {
        TrackedItem::create(['user_id' => $this->actor->id, 'name' => 'Speak Up', 'slug' => $slug, 'is_active' => true]);
    }

    expect(g7MaterializeError($this, $token))->toBe(__('form_errors.multiple_references_have_this_name_select_the_desired_one_from_the_list'))
        ->and(TrackedItem::count())->toBe(2);
});

function g7LogoToken(User $actor, string $path): string
{
    return Crypt::encryptString(json_encode(['actor_id' => $actor->id, 'path' => $path, 'expires_at' => now()->addDay()->timestamp]));
}

test('pending logo storage failures and invalid tokens are reported', function () {
    $service = app(PendingReferenceLogoService::class);
    Storage::fake('local');
    Storage::fake('public');

    expect(fn () => $service->temporaryPath($this->actor, 'garbage'))->toThrow(ValidationException::class)
        ->and(fn () => $service->temporaryPath($this->actor, Crypt::encryptString('not json')))->toThrow(ValidationException::class);

    $path = 'pending-reference-logos/'.$this->actor->id.'/notes.txt';
    Storage::disk('local')->put($path, 'plain text');
    expect(fn () => $service->persist($this->actor, ['logo_upload_token' => g7LogoToken($this->actor, $path)]))->toThrow(ValidationException::class)
        ->and(Storage::disk('public')->allFiles())->toBe([]);

    Storage::shouldReceive('disk')->andReturn($disk = Mockery::mock());
    $disk->shouldReceive('exists')->andReturnTrue();
    $disk->shouldReceive('get')->andReturn(UploadedFile::fake()->image('a.png')->getContent());
    $disk->shouldReceive('put')->andReturnFalse();
    $disk->shouldReceive('delete')->once()->with(Mockery::pattern('#^reference-logos/.+\.png$#'));

    expect(fn () => $service->persist($this->actor, ['logo_upload_token' => g7LogoToken($this->actor, $path)]))->toThrow(RuntimeException::class, 'Unable to persist reference logo.');
});

test('a logo upload that cannot be stored throws', function () {
    $file = Mockery::mock(UploadedFile::class);
    $file->shouldReceive('store')->andReturnFalse();

    expect(fn () => app(PendingReferenceLogoService::class)->upload($this->actor, $file))->toThrow(RuntimeException::class, 'Unable to store temporary logo.');
});
