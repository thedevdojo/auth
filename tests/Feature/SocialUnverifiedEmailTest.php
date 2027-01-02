<?php

use Devdojo\Auth\Models\User as AuthUser;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

/*
 * A social sign-in creates its account as verified, and claims an email
 * account with the same address. Both rest on the provider having verified
 * that address. Google says whether it has (`email_verified`): an address it
 * says it has NOT verified creates nothing and claims nothing. A provider
 * that says nothing is taken at its word, as before.
 */

beforeEach(function () {
    // Apps like Wave extend the package model; a bare Laravel app's User has no social providers.
    if (! method_exists(config('auth.providers.users.model'), 'socialProviders')) {
        config(['auth.providers.users.model' => AuthUser::class]);
    }

    config([
        'devdojo.auth.settings.registration_enabled' => true,
        'devdojo.auth.providers.google.active' => true,
    ]);
    Event::fake([Registered::class, Verified::class]);
});

function socialSignInUsers(): string
{
    return config('auth.providers.users.model');
}

function socialSignInSaying(string $email, array $raw, string $id = 'verified-test-id')
{
    $socialUser = (new SocialiteUser)->setRaw($raw)->map([
        'id' => $id, 'nickname' => null, 'name' => 'Verified Test', 'email' => $email, 'avatar' => null,
    ])->setToken('fake-token');
    $provider = Mockery::mock();
    $provider->shouldReceive('user')->once()->andReturn($socialUser);
    Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);

    return test()->get('/auth/google/callback');
}

it('refuses a new account when the provider says the email is not verified', function ($raw) {
    $users = socialSignInUsers()::count();

    socialSignInSaying('not-verified@example.test', $raw)
        ->assertRedirect(route('auth.login'))
        ->assertSessionHas('error', fn ($error) => str_contains($error, 'has not verified the email address'));

    expect(socialSignInUsers()::count())->toBe($users)
        ->and(DB::table('social_provider_user')->where('provider_user_id', 'verified-test-id')->exists())->toBeFalse();
    $this->assertGuest();
    Event::assertNotDispatched(Registered::class);
})->with([
    'email_verified false' => [['email_verified' => false]],
    'the older verified_email false' => [['verified_email' => false]],
    'the word false' => [['email_verified' => 'false']],
    'zero' => [['email_verified' => 0]],
]);

it('never links or verifies an existing account for an unverified provider email', function () {
    $attributes = ['name' => 'Someone', 'email' => 'existing@example.test', 'password' => bcrypt('a-password-123'), 'email_verified_at' => null];

    // Apps like Wave add a required username column to the users table.
    if (Schema::hasColumn('users', 'username')) {
        $attributes['username'] = uniqid('unverified-');
    }

    $user = socialSignInUsers()::forceCreate($attributes);

    socialSignInSaying('existing@example.test', ['email_verified' => false])
        ->assertRedirect(route('auth.login'))
        ->assertSessionHas('error', fn ($error) => str_contains($error, 'has not verified the email address'));

    expect($user->fresh()->email_verified_at)->toBeNull()
        ->and(DB::table('social_provider_user')->where('user_id', $user->id)->exists())->toBeFalse();
    $this->assertGuest();
    Event::assertNotDispatched(Verified::class);
});

it('creates a verified account when the provider says the email is verified, or says nothing', function ($raw) {
    socialSignInSaying('fine@example.test', $raw)->assertRedirect();

    $user = socialSignInUsers()::where('email', 'fine@example.test')->sole();
    expect($user->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($user);
    Event::assertDispatched(Registered::class);
})->with([
    'email_verified true' => [['email_verified' => true]],
    'nothing said' => [[]],
    'said as null' => [['email_verified' => null, 'verified_email' => null]],
]);

it('still signs in an identity that is already linked, whatever is said of the email today', function () {
    socialSignInSaying('linked@example.test', ['email_verified' => true], 'linked-id')->assertRedirect();
    $user = socialSignInUsers()::where('email', 'linked@example.test')->sole();
    auth()->logout();

    socialSignInSaying('linked@example.test', ['email_verified' => false], 'linked-id')->assertRedirect();

    $this->assertAuthenticatedAs($user);
});
