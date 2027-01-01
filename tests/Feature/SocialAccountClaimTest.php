<?php

use Devdojo\Auth\Events\UnverifiedAccountClaimed;
use Devdojo\Auth\Models\User as AuthUser;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Volt\Volt;

beforeEach(function () {
    // Apps like Wave extend the package model; a bare Laravel app's User has no social providers.
    if (! method_exists(config('auth.providers.users.model'), 'socialProviders')) {
        config(['auth.providers.users.model' => AuthUser::class]);
    }

    config([
        'devdojo.auth.settings.registration_enabled' => true,
        'devdojo.auth.settings.enable_email_registration' => true,
        'devdojo.auth.settings.registration_include_name_field' => false,
        'devdojo.auth.settings.registration_show_password_same_screen' => true,
        'devdojo.auth.settings.registration_include_password_confirmation_field' => false,
    ]);
});

function claimThroughGoogle(string $email, string $id = 'google-owner-1')
{
    $socialUser = (new SocialiteUser)->map([
        'id' => $id, 'nickname' => 'owner', 'name' => 'Address Owner', 'email' => $email, 'avatar' => null,
    ])->setToken('fake-token');
    $provider = Mockery::mock();
    $provider->shouldReceive('user')->once()->andReturn($socialUser);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    return test()->get('/auth/google/callback');
}

function passwordLoginWith(string $email, string $password)
{
    return Volt::test('auth.login')
        ->set('email', $email)
        ->set('showPasswordField', true)
        ->set('password', $password)
        ->call('authenticate');
}

function claimUserModel(): string
{
    return config('auth.providers.users.model');
}

function unverifiedAccount(array $attributes = [])
{
    $attributes = array_merge([
        'name' => 'Someone Else',
        'email' => 'owner@example.test',
        'password' => Hash::make('set-by-someone-else-123'),
    ], $attributes);

    // Apps like Wave add a required username column to the users table.
    if (Schema::hasColumn('users', 'username')) {
        $attributes['username'] = uniqid('claim-');
    }

    return claimUserModel()::forceCreate($attributes);
}

it('removes the password of an email sign-up when the address owner signs in with a provider', function (bool $requireVerification) {
    config(['devdojo.auth.settings.registration_require_email_verification' => $requireVerification]);
    Event::fake([UnverifiedAccountClaimed::class, Verified::class]);

    Volt::test('auth.register')
        ->set('email', 'owner@example.test')
        ->set('password', 'set-by-someone-else-123')
        ->call('register');
    $account = claimUserModel()::where('email', 'owner@example.test')->firstOrFail();
    expect($account->email_verified_at)->toBeNull()->and($account->remember_token)->not->toBeNull();
    Auth::logout();

    claimThroughGoogle('owner@example.test');

    $this->assertAuthenticatedAs($account);
    $account->refresh();
    expect($account->email_verified_at)->not->toBeNull()
        ->and($account->password)->toBeNull()
        ->and($account->remember_token)->toBeNull()
        ->and($account->socialProviders()->pluck('provider_slug')->all())->toBe(['google']);
    Event::assertDispatched(Verified::class);
    Event::assertDispatched(UnverifiedAccountClaimed::class, fn ($event) => $event->user->is($account) && $event->provider === 'google');
    Auth::logout();

    passwordLoginWith('owner@example.test', 'set-by-someone-else-123');
    $this->assertGuest();
})->with(['verification required' => [true], 'verification not required' => [false]]);

it('removes two factor authentication set up before the claim', function () {
    $account = unverifiedAccount();
    $account->forceFill([
        'two_factor_secret' => encrypt('SECRET'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    claimThroughGoogle('owner@example.test');

    $account->refresh();
    expect($account->two_factor_secret)->toBeNull()
        ->and($account->two_factor_recovery_codes)->toBeNull()
        ->and($account->two_factor_confirmed_at)->toBeNull();
});

it('ends the database sessions of the claimed account only', function () {
    if (! Schema::hasTable('sessions')) {
        $this->markTestSkipped('No sessions table in this app.');
    }

    config(['session.driver' => 'database']);
    $account = unverifiedAccount();
    $other = unverifiedAccount(['email' => 'other@example.test']);
    foreach ([[$account, 'claimed-session'], [$other, 'other-session']] as [$user, $id]) {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->getKey(), 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => '', 'last_activity' => time(),
        ]);
    }

    claimThroughGoogle('owner@example.test');

    expect(DB::table('sessions')->where('id', 'claimed-session')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'other-session')->exists())->toBeTrue();
});

it('keeps the password of a verified account when a provider is linked to it', function () {
    Event::fake([UnverifiedAccountClaimed::class]);
    $account = unverifiedAccount([
        'email' => 'verified@example.test',
        'password' => Hash::make('owner-password-123'),
        'email_verified_at' => now(),
    ]);

    claimThroughGoogle('verified@example.test', 'google-owner-2');
    $this->assertAuthenticatedAs($account);
    Event::assertNotDispatched(UnverifiedAccountClaimed::class);
    Auth::logout();

    passwordLoginWith('verified@example.test', 'owner-password-123')->assertHasNoErrors();
    $this->assertAuthenticatedAs($account);
});
