<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->user->assignRole('user');
    $this->token = $this->user->createToken('My phone');
    $this->withToken($this->token->plainTextToken);
});

it('lists where the account is signed in and signs the other places out', function () {
    $other = $this->user->createToken('Old tablet');
    DB::table('sessions')->insert(['id' => 'browser-1', 'user_id' => $this->user->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'Mozilla/5.0 (Macintosh) Firefox/130.0', 'payload' => '', 'last_activity' => now()->timestamp]);

    $this->getJson(route('api.v1.sessions.index'))
        ->assertSuccessful()
        ->assertJsonCount(3, 'data')
        ->assertJsonFragment(['label' => 'My phone', 'is_current' => true])
        ->assertJsonFragment(['id' => 'browser-1', 'kind' => 'web']);

    $this->deleteJson(route('api.v1.sessions.app.destroy', $this->token->accessToken->id))->assertUnprocessable();
    $this->deleteJson(route('api.v1.sessions.app.destroy', $other->accessToken->id))->assertNoContent();
    $this->deleteJson(route('api.v1.sessions.web.destroy', 'browser-1'))->assertNoContent();
    $this->deleteJson(route('api.v1.sessions.web.destroy', 'browser-1'))->assertNotFound();

    $this->user->createToken('Another');
    $this->deleteJson(route('api.v1.sessions.destroy-others'))->assertNoContent();

    expect($this->user->tokens()->pluck('name')->all())->toBe(['My phone']);
});

it('does not revoke the token of another account', function () {
    $foreign = User::factory()->create()->createToken('theirs');

    $this->deleteJson(route('api.v1.sessions.app.destroy', $foreign->accessToken->id))->assertNotFound();
});

it('saves and serves the profile picture', function () {
    Storage::fake('public');

    $url = $this->post(route('api.v1.profile.avatar.store'), ['avatar' => UploadedFile::fake()->image('me.png')], ['Accept' => 'application/json'])
        ->assertSuccessful()
        ->json('avatar_url');

    expect($url)->toContain('signature=');
    // The signed URL alone is enough: images are loaded without the token.
    $this->withoutToken()->get($url)->assertSuccessful();
    $this->get(strtok($url, '?'))->assertForbidden();

    $this->withToken($this->token->plainTextToken)
        ->deleteJson(route('api.v1.profile.avatar.destroy'))
        ->assertSuccessful()
        ->assertJsonPath('avatar_url', null);
    $this->get($url)->assertNotFound();
});

it('serves references movements, brands and channel authorization to the app', function () {
    $this->getJson(route('api.v1.tracked-items.movements.options'))->assertSuccessful()->assertJsonStructure(['items']);
    $this->getJson(route('api.v1.tracked-items.movements.history'))->assertSuccessful();
    $this->getJson(route('api.v1.brands.index'))->assertSuccessful()->assertJsonStructure(['data']);

    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'key', 'broadcasting.connections.reverb.secret' => 'secret', 'broadcasting.connections.reverb.app_id' => 'app']);
    require base_path('routes/channels.php');

    $this->postJson(route('api.v1.broadcasting.auth'), ['socket_id' => '1.1', 'channel_name' => "private-users.{$this->user->uuid}.notifications"])
        ->assertSuccessful()
        ->assertJsonStructure(['auth']);
    $this->postJson(route('api.v1.broadcasting.auth'), ['socket_id' => '1.1', 'channel_name' => 'private-users.someone-else.notifications'])
        ->assertForbidden();
});
