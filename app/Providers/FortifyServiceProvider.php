<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Listeners\AlertOnAuthAnomaly;
use App\Models\User;
use App\Support\AccountSuspension;
use App\Support\AppSignIn;
use App\Support\ThrottleKey;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // /forgot-password answers the same whatever the address. Fortify's
        // failure response said "We can't find a user with that email address"
        // — a list of who has an account here, one guess at a time — and the
        // broker's per-account throttle said "please wait" only for an address
        // that exists. Either failure now reads as the success does; the mail
        // simply never comes.
        $this->app->bind(
            FailedPasswordResetLinkRequestResponse::class,
            fn () => new SuccessfulPasswordResetLinkRequestResponse(Password::RESET_LINK_SENT),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A signed-in user who lands on /login is bounced to `/`, which resolves
        // their landing-page preference. Without this the framework's own default
        // (/dashboard) wins here, and only here — every other post-auth redirect
        // reads config('fortify.home').
        RedirectIfAuthenticated::redirectUsing(fn () => route('home'));

        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        // Accounts created through Google or a passkey have a null password;
        // they must never match a password login until one is set (via the
        // password-reset flow or the security-settings page).
        Fortify::authenticateUsing(function (Request $request) {
            $user = User::query()->where('email', $request->email)->first();

            // The database's idea of the same address is wider than the login
            // limiter's. MySQL's collation ignores a zero-width space and folds
            // an accent, so a variant found this account while being counted in
            // a bucket of its own: unlimited guesses at one password. Only the
            // address itself, in any case, may test it. Fortify's own fix
            // (GHSA-j2hx-42rj-gx4f) keys the limiter on the account instead,
            // which would let a shared bucket say that an address has one.
            if ($user && Str::lower($user->email) !== Str::lower($request->email)) {
                $user = null;
            }

            // Nothing to check still costs one hash, as a wrong password does.
            // Skipping it answered in a fraction of the time, and so said which
            // addresses have a password here. Not a fixed minimum wait, which
            // hides nothing on a host where a hash takes longer than the wait.
            if ($user?->password === null) {
                Hash::make('nothing to check');

                return null;
            }

            if (Hash::check($request->password, $user->password)) {
                // A honey account never signs in, even with the right password.
                // It is a real row, so whoever controls its mailbox (a lapsed
                // domain, a lost forward) could reset the password and hold a
                // real session. Refused here it reads exactly like a wrong
                // password, and Failed still trips AlertOnHoneyAccount. After
                // the hash, like suspension below, so timing marks nothing.
                // the hosting operator's tripwire notes.
                if (in_array(strtolower($user->email), config('finuoso.alerts.honey_emails', []), true)) {
                    return null;
                }

                // Suspension is checked *after* the password, and the ordering is
                // the security property: checking first would turn /login into an
                // oracle telling any caller which addresses are suspended, which
                // is a list of accounts worth attacking elsewhere.
                //
                // And it throws rather than returning null. Returning null gives
                // "these credentials do not match our records", which is a lie to
                // somebody whose credentials were right, and sends them into a
                // password-reset loop that cannot end. EnsureNotSuspended would
                // catch them a moment later either way; this is about telling
                // them the truth, not about the door.
                if ($user->isSuspended()) {
                    throw ValidationException::withMessages([
                        Fortify::username() => AccountSuspension::message(),
                    ]);
                }

                return $user;
            }

            return null;
        });

        Fortify::loginView(fn (Request $request) => view('auth.login', [
            'googleSignIn' => config('services.google.client_id') && ! AppSignIn::hidesSocial($request),
        ]));
        Fortify::twoFactorChallengeView(fn () => view('auth.two-factor-challenge'));
        Fortify::requestPasswordResetLinkView(fn () => view('auth.forgot-password'));
        Fortify::resetPasswordView(fn (Request $request) => view('auth.reset-password', ['request' => $request]));
        Fortify::confirmPasswordView(fn () => view('auth.confirm-password'));

        // Two limits, not one, because they answer different attacks and neither
        // sees the other's. The per-email key stops one account being ground down;
        // it is blind to a single password tried against five hundred addresses,
        // since every attempt lands in a fresh bucket. The per-IP key is what
        // catches that, and it is why the pair has to be returned together —
        // ThrottleRequests applies every limit a limiter returns.
        //
        // Both key on ThrottleKey::ip(), an IPv6 address cut to its /64, since
        // one connection may use any address in its /64. And both are blind to
        // a guesser spreading attempts on one account across many addresses,
        // which is what the third limit is for: per account and nothing else,
        // set where a person never reaches it. Its cost is deliberate and
        // bounded — someone who knows an address can hold its *password*
        // sign-in shut for up to an hour — while Google, passkeys and a
        // password reset all go round it.
        //
        // The third limit is also the only one that tells anyone. A trip on it
        // is one account being guessed from many addresses, which neither the
        // 429s at the edge nor AlertOnAuthAnomaly's per-address count can see.
        // Its response callback schedules the alert and then throws exactly the
        // exception ThrottleRequests builds when there is no callback, with the
        // headers it computed, so the 429 is byte-for-byte the default one.
        // The alert is deferred past the response (always: true, since deferred
        // work skips a 4xx otherwise), so whether the address belongs to an
        // account cannot show in the answer or in how long it took. Not
        // Lockout: that would fire on every throttled request, of all three.
        RateLimiter::for('login', function (Request $request) {
            $submitted = (string) $request->input(Fortify::username());
            $email = Str::transliterate(Str::lower($submitted));
            $ip = ThrottleKey::ip($request);
            $perAccount = (int) config('finuoso.limits.login_per_account_per_hour');

            return [
                Limit::perMinute(5)->by($email.'|'.$ip),
                // Well above a household sharing one NAT address and mistyping a
                // password, and far below a spray worth running.
                Limit::perMinute(20)->by('login-ip:'.$ip),
                Limit::perHour($perAccount)->by('login-email:'.$email)
                    ->response(function (Request $request, array $headers) use ($submitted, $email, $perAccount) {
                        $address = (string) $request->ip();

                        defer(
                            fn () => app(AlertOnAuthAnomaly::class)->accountCapReached($email, $submitted, $address, $perAccount),
                            always: true,
                        );

                        throw new ThrottleRequestsException('Too Many Attempts.', null, $headers);
                    }),
            ];
        });

        // Everything else Fortify registers. Applied through fortify.middleware
        // (config/fortify.php), which wraps the package's whole route group — the
        // only way to reach /forgot-password and /reset-password without publishing
        // its routes. Both shipped with no rate limit of any kind: their sole
        // middleware was `guest`.
        RateLimiter::for('fortify', function (Request $request) {
            // The reset endpoints get their own, tighter budget. A request to
            // /forgot-password queues an email to whatever address it names, so a
            // generous limit here is a mail relay pointed at strangers — and the
            // password broker's own throttle is per-account, which does nothing
            // about one attacker walking a list. /reset-password is included
            // because it is where a token would be brute-forced.
            if ($request->routeIs('password.email', 'password.update')) {
                return Limit::perMinute(5)->by('pw:'.ThrottleKey::ip($request));
            }

            return Limit::perMinute(30)->by($request->user()?->id ?: ThrottleKey::ip($request));
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });
    }
}
