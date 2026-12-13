<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\SocialIdentity;
use App\Models\User;
use App\Support\AccountSuspension;
use App\Support\RecentAuthentication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Socialite\Contracts\User as SocialUser;
use Laravel\Socialite\Facades\Socialite;

class SocialAuthController extends Controller
{
    public function redirect(Request $request, string $provider): RedirectResponse
    {
        $this->ensureSupported($provider);

        // This route is deliberately shared between a guest signing in and a
        // signed-in user linking a new provider from Security settings (see the
        // routes/web.php comment). Only the second case is a step-up: attaching
        // a provider identity grants a permanent second way in, so a stolen idle
        // session must not be able to start that round trip — see the matching
        // check in callback() case 2, which is what actually writes the link and
        // stays the real gate if this one is ever bypassed.
        if (Auth::check() && ! RecentAuthentication::isRecent()) {
            return redirect()->route('settings.security')->withErrors([
                'social' => 'Please sign in again before linking a new account.',
            ]);
        }

        // Carries the reader's own "Remember me" choice through the OAuth round
        // trip — see loginAndRedirect(), which is the only place it is read back.
        // Irrelevant to the linking path above, but harmless to stash regardless.
        $request->session()->put('social.remember', $request->boolean('remember'));

        return Socialite::driver($provider)->redirect();
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $this->ensureSupported($provider);

        try {
            $social = Socialite::driver($provider)->user();
        } catch (\Throwable) {
            return redirect()
                ->route(Auth::check() ? 'settings.security' : 'login')
                ->withErrors(['email' => ucfirst($provider).' sign-in failed — please try again.']);
        }

        // 1. Identity we already know → sign that user in.
        $identity = SocialIdentity::query()
            ->where('provider', $provider)
            ->where('provider_id', $social->getId())
            ->first();

        if ($identity) {
            if (Auth::check() && Auth::id() !== $identity->user_id) {
                return redirect()->route('settings.security')
                    ->withErrors(['social' => 'That '.ucfirst($provider).' account is already linked to a different Finuoso user.']);
            }

            return $this->loginAndRedirect($request, $identity->user);
        }

        // 2. Signed in (came from "Link" on the settings page) → attach identity.
        //    Gated on the same fresh factor as redirect() above — checked again
        //    here because this is the call that actually writes the link, and the
        //    window can lapse during the round trip to the provider and back.
        if (Auth::check()) {
            if (! RecentAuthentication::isRecent()) {
                return redirect()->route('settings.security')->withErrors([
                    'social' => 'Please sign in again before linking a new account.',
                ]);
            }

            $this->createIdentity(Auth::user(), $provider, $social);

            return redirect()->route('settings.security')
                ->with('status', ucfirst($provider).' account linked.');
        }

        // 3. Arrived from an invite page → create the account, but only if the
        //    provider email matches the invited address exactly.
        if ($token = $request->session()->pull('invite_token')) {
            return $this->acceptInvitation($request, $provider, $social, $token);
        }

        // 4. Nothing matched. We deliberately do NOT auto-link a provider identity
        //    to an existing account just because the emails match — that would let
        //    anyone who controls a matching mailbox take over an account (and slip
        //    past an enrolled second factor). Linking is opt-in from Settings.
        return redirect()->route('login')->withErrors([
            'email' => 'That '.ucfirst($provider).' account is not connected to Finuoso. '
                .'If you already have an account, sign in and link it from Security settings; otherwise ask for an invitation.',
        ]);
    }

    public function unlink(Request $request, SocialIdentity $identity): RedirectResponse
    {
        abort_unless($identity->user_id === $request->user()->id, 404);

        // Lockout guard: never remove the only way into the account.
        $hasOtherWayIn = $request->user()->password !== null
            || $request->user()->socialIdentities()->whereKeyNot($identity->id)->exists()
            || $request->user()->passkeys()->exists();

        if (! $hasOtherWayIn) {
            return redirect()->route('settings.security')->withErrors([
                'social' => 'Set a password before unlinking — this is currently your only way to sign in.',
            ]);
        }

        $identity->delete();

        return redirect()->route('settings.security')
            ->with('status', ucfirst($identity->provider).' account unlinked.');
    }

    private function acceptInvitation(
        Request $request,
        string $provider,
        SocialUser $social,
        string $token,
    ): RedirectResponse {
        $invitation = Invitation::findValidByPlainToken($token);

        if (! $invitation) {
            return redirect()->route('login')
                ->withErrors(['email' => 'That invitation is no longer valid.']);
        }

        if (! Str::of($social->getEmail())->lower()->exactly(Str::lower($invitation->email))) {
            return redirect()->route('invite.show', $token)->withErrors([
                'social' => ucfirst($provider)." returned {$social->getEmail()}, but the invitation is for {$invitation->email}. Use the matching account, or create a password instead.",
            ]);
        }

        $user = DB::transaction(function () use ($invitation, $provider, $social) {
            // forceCreate: neither email nor email_verified_at is fillable.
            $user = User::query()->forceCreate([
                'name' => $social->getName() ?: Str::before($invitation->email, '@'),
                'email' => $invitation->email,
                'email_verified_at' => now(),
            ]);
            $invitation->update(['accepted_at' => now()]);
            $this->createIdentity($user, $provider, $social);

            return $user;
        });

        // No categories are seeded, so straight to the first-run setup, once:
        // see InviteAcceptController::store.
        return $this->loginAndRedirect($request, $user, route('budget.setup.start'));
    }

    private function loginAndRedirect(Request $request, User $user, ?string $to = null): RedirectResponse
    {
        // Refused before anything else, and before the two-factor handoff below:
        // a suspended account must not be walked as far as the TOTP challenge,
        // which would read as the sign-in having worked.
        //
        // This is the second of the three enforcement points. EnsureNotSuspended
        // would catch them on the very next request either way — what this adds
        // is the honest sentence and a quiet auth log, since otherwise a
        // successful provider sign-in writes an "authenticated" line and creates
        // a session row that the next request immediately tears down.
        //
        // No oracle concern here, unlike the password path: reaching this point
        // already required completing the provider's own sign-in as the owner of
        // that identity, so the caller is not learning anything about an account
        // that is not theirs.
        if ($user->isSuspended()) {
            return redirect()->route('login')
                ->withErrors(['email' => AccountSuspension::message()]);
        }

        // The reader's own choice, carried through the OAuth round trip by
        // redirect() above — not unconditionally true, which would widen a
        // stolen-session theft window on every Google sign-in regardless of intent.
        $remember = $request->session()->pull('social.remember', false);

        // Honor an enrolled second factor. A provider mailbox compromise must not
        // walk straight past TOTP the user explicitly turned on, so hand off to
        // Fortify's two-factor challenge exactly the way the password path does.
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put([
                'login.id' => $user->getKey(),
                'login.remember' => $remember,
            ]);
            TwoFactorAuthenticationChallenged::dispatch($user);

            return redirect()->route('two-factor.login');
        }

        Auth::login($user, remember: $remember);
        $request->session()->regenerate();

        // A fresh provider assertion is a strong authentication; record it so a
        // passwordless account can set its first password and manage passkeys
        // this session (see App\Support\RecentAuthentication).
        RecentAuthentication::stamp();

        return $to !== null ? redirect($to) : redirect()->intended(route('home'));
    }

    private function createIdentity(User $user, string $provider, SocialUser $social): void
    {
        // forceFill for the owner: `user_id` is out of $fillable (see
        // BelongsToUser) and this runs on the provider callback, where the
        // account being linked is frequently not yet the signed-in one.
        $identity = new SocialIdentity([
            'provider' => $provider,
            'provider_id' => $social->getId(),
            'email' => $social->getEmail(),
            'name' => $social->getName(),
            'avatar_url' => $social->getAvatar(),
        ]);

        $identity->forceFill(['user_id' => $user->id])->save();
    }

    private function ensureSupported(string $provider): void
    {
        abort_unless(in_array($provider, config('services.socialite_providers', []), true), 404);
    }
}
