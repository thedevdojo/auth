<?php

namespace Devdojo\Auth\Http\Controllers;

use Devdojo\Auth\Events\UnverifiedAccountClaimed;
use Devdojo\Auth\Helper;
use Devdojo\Auth\Models\SocialProvider;
use Devdojo\Auth\Models\SocialProviderUser;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Laravel\Socialite\Facades\Socialite;

class SocialController
{
    /**
     * This controller refuses a provider identity whose email the provider
     * says is not verified (see saysEmailIsUnverified). An app can ask
     * `defined(SocialController::class.'::CHECKS_EMAIL_VERIFIED')` before it
     * switches on a provider that reports unverified addresses, such as Google.
     */
    public const CHECKS_EMAIL_VERIFIED = true;

    public function __construct() {}

    public function redirect(Request $request, string $driver): RedirectResponse
    {
        $this->dynamicallySetSocialProviderCredentials($driver);

        $provider = Socialite::driver($driver);
        $scopes = config('devdojo.auth.providers.'.$driver.'.scopes');

        // Only OAuth 2 providers have scopes, Socialite's default Twitter driver is OAuth 1.
        if (! empty($scopes)) {
            $provider->scopes((array) $scopes);
        }

        return $provider->redirect();
    }

    private function dynamicallySetSocialProviderCredentials($provider)
    {
        $socialProvider = $this->getProviderCredentialsWithOverrides($provider);

        Config::set('services.'.$provider.'.client_id', $socialProvider->client_id);
        Config::set('services.'.$provider.'.client_secret', $socialProvider->client_secret);
        Config::set('services.'.$provider.'.redirect', '/auth/'.$provider.'/callback');

    }

    private function getProviderCredentialsWithOverrides($provider)
    {
        $socialProvider = SocialProvider::where('slug', $provider)->first();

        switch ($provider) {
            case 'facebook':
                $socialProvider->client_id = sprintf('%d', $socialProvider->client_id);
                break;
        }

        return $socialProvider;
    }

    public function callback(Request $request, $driver)
    {
        $this->dynamicallySetSocialProviderCredentials($driver);

        try {
            $socialiteUser = Socialite::driver($driver)->user();
            $providerUser = $this->findOrCreateProviderUser($socialiteUser, $driver);

            if ($providerUser instanceof RedirectResponse) {
                return $providerUser; // This is an error redirect
            }

            Auth::login($providerUser->user);

            // Honor url.intended — a funnel that parked a destination before
            // sending the user through OAuth (e.g. a pending build's /launch)
            // must survive the social round trip, exactly like a password
            // login would. The configured redirect stays the fallback.
            return redirect()->intended(config('devdojo.auth.settings.redirect_after_auth'));
        } catch (\Exception $e) {
            return redirect()->route('auth.login')->with('error', 'An error occurred during authentication. Please try again.');
        }
    }

    private function findOrCreateProviderUser($socialiteUser, $driver)
    {
        $providerUser = SocialProviderUser::where('provider_slug', $driver)
            ->where('provider_user_id', $socialiteUser->getId())
            ->first();

        if ($providerUser) {
            return $providerUser;
        }

        // Validate new accounts and provider links before writing either table.
        // Existing linked identities above can still sign in if profile data changes.
        Validator::make([
            'name' => $socialiteUser->getName(),
            'email' => $socialiteUser->getEmail(),
        ], [
            'name' => 'nullable|string|max:191',
            'email' => 'required|string|email|max:191',
        ])->validate();

        // A provider that says it has NOT verified the address vouches for
        // nobody: its word would create an account as verified, or hand an
        // existing account with that email to whoever typed it there.
        if ($this->saysEmailIsUnverified($socialiteUser)) {
            $name = config('devdojo.auth.providers.'.$driver.'.name') ?: Helper::convertSlugToTitle($driver);

            return redirect()->route('auth.login')->with('error',
                "{$name} has not verified the email address on that account. Verify it with {$name} first, or log in another way.");
        }

        $user = app(config('auth.providers.users.model'))->where('email', $socialiteUser->getEmail())->first();

        // If no existing user and registrations are disabled, reject the request
        if (! $user && ! config('devdojo.auth.settings.registration_enabled', true)) {
            return redirect()->route('auth.login')->with('error',
                config('devdojo.auth.language.register.registrations_disabled', 'Registrations are currently disabled.'));
        }

        if ($user) {
            $existingProvider = $user->socialProviders()->first();
            if ($existingProvider) {
                return redirect()->route('auth.login')->with('error',
                    "This email is already associated with a {$existingProvider->provider_slug} account. Please login using that provider.");
            }
        }

        return DB::transaction(function () use ($socialiteUser, $driver, $user) {
            $claimed = $user && is_null($user->email_verified_at);

            if ($claimed) {
                $this->claimUnverifiedAccount($user);
            }

            $user = $user ?? $this->createUser($socialiteUser);
            $providerUser = $this->createSocialProviderUser($user, $socialiteUser, $driver);

            if ($claimed) {
                event(new UnverifiedAccountClaimed($user, $driver));
            }

            return $providerUser;
        });
    }

    /**
     * Whether the provider's own answer says the email is not verified.
     * Google says `email_verified` (Socialite keeps its older `verified_email`
     * beside it). A provider that says nothing of it is taken at its word, as
     * before: GitHub's driver only ever hands over a verified address.
     */
    private function saysEmailIsUnverified($socialiteUser): bool
    {
        $raw = $socialiteUser->user ?? null;

        if (! is_array($raw)) {
            return false;
        }

        foreach (['email_verified', 'verified_email'] as $key) {
            // Only a plain "no" counts. Left out or null is a provider that
            // does not say (Socialite fills `verified_email` with null then).
            if (in_array($raw[$key] ?? null, [false, 0, '0', 'false'], true)) {
                return true;
            }
        }

        return false;
    }

    // Nobody proved they owned this address when the account was created, so drop the
    // sign-in methods set up before. The owner can set a password through the reset flow.
    private function claimUnverifiedAccount($user): void
    {
        $attributes = ['email_verified_at' => now(), 'password' => null, 'remember_token' => null];

        $columns = Schema::connection($user->getConnectionName())->getColumnListing($user->getTable());
        foreach (['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'] as $column) {
            if (in_array($column, $columns)) {
                $attributes[$column] = null;
            }
        }

        $user->forceFill($attributes)->save();

        // Only database sessions can be found per user. Clearing the remember token
        // already ends "remember me" logins on every driver.
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->delete();
        }

        event(new Verified($user));
    }

    private function createUser($socialiteUser)
    {
        $user = app(config('auth.providers.users.model'))->create([
            'name' => $socialiteUser->getName(),
            'email' => $socialiteUser->getEmail(),
            'email_verified_at' => now(),
        ]);

        // A social signup IS a registration — fire the framework event so
        // Registered listeners (welcome emails, funnel persistence) run for
        // this path too. The verification listener no-ops: the account is
        // created pre-verified above.
        event(new Registered($user));

        return $user;
    }

    private function createSocialProviderUser($user, $socialiteUser, $driver)
    {
        return $user->socialProviders()->create([
            'provider_slug' => $driver,
            'provider_user_id' => $socialiteUser->getId(),
            'nickname' => $socialiteUser->getNickname(),
            'name' => $socialiteUser->getName(),
            'email' => $socialiteUser->getEmail(),
            'avatar' => $socialiteUser->getAvatar(),
            'provider_data' => json_encode($socialiteUser->user),
            'token' => $socialiteUser->token,
            'refresh_token' => $socialiteUser->refreshToken,
            'token_expires_at' => $socialiteUser->expiresIn ? now()->addSeconds($socialiteUser->expiresIn) : null,
        ]);
    }
}
