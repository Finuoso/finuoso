<?php

namespace App\Http\Controllers;

use App\Services\ConnectedApps;
use App\Enums\RevocationReason;
use App\Services\SessionRevoker;
use App\Support\RecentAuthentication;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SecuritySettingsController extends Controller
{
    public function __construct(private readonly ConnectedApps $connectedApps) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        $pending = $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null;
        $enabled = $user->hasEnabledTwoFactorAuthentication();

        // QR code, setup key, and recovery codes are only rendered while the
        // session has a fresh password confirmation, mirroring the guard on
        // Fortify's own endpoints for the same secrets.
        $passwordConfirmed = RecentAuthentication::isRecent();

        return view('settings.security', [
            'twoFactorEnabled' => $enabled,
            'twoFactorPending' => $pending,
            'passwordConfirmed' => $passwordConfirmed,
            'twoFactorQrSvg' => $pending && $passwordConfirmed ? $user->twoFactorQrCodeSvg() : null,
            'twoFactorSetupKey' => $pending && $passwordConfirmed ? decrypt($user->two_factor_secret) : null,
            'recoveryCodes' => ($enabled || $pending) && $passwordConfirmed ? $user->recoveryCodes() : [],
            'sessions' => $sessions = $this->sessions($request),
            'socialIdentities' => $user->socialIdentities()->orderBy('provider')->get(),
            'passkeys' => $user->passkeys()->latest()->get(),
            'connectedApps' => $apps = $this->connectedApps->forUser($user),
            'signOutConfirm' => $this->signOutConfirm($sessions, $apps->pluck('client')->unique()->values()->all()),
        ]);
    }

    /**
     * The sentence "Sign out everywhere else" asks before it runs, naming what
     * ends — an app in particular, since it is listed on a different card and
     * its owner has to sign it in again on the device itself.
     *
     * @param  list<object>  $sessions
     * @param  list<string>  $apps
     */
    private function signOutConfirm(array $sessions, array $apps): string
    {
        $others = count(array_filter($sessions, fn ($s) => ! $s->is_current));

        $ends = $others > 0
            ? trans_choice('{1} the :count other session listed here|[2,*] the :count other sessions listed here', $others)
            : 'any other session';

        $message = "Sign out everywhere else? This ends {$ends} and every \"remember me\" sign-in on another device";

        if ($apps !== []) {
            $message .= ', and disconnects '.implode(', ', $apps)
                .(count($apps) === 1 ? ', which' : ', each of which')
                .' will have to be signed in again on its device';
        }

        return $message.'. You stay signed in here.';
    }

    /**
     * Disconnect one app or device signed in through the client API. No step-up:
     * this only ever takes access away, and a stolen session that disconnects the
     * owner's phone has done nothing the owner cannot undo by signing in again.
     */
    public function destroyConnectedApp(Request $request, string $token): RedirectResponse
    {
        abort_unless($this->connectedApps->revoke($request->user(), $token), 404);

        return redirect()->route('settings.security')->with('status', 'Disconnected.');
    }

    /**
     * Sign out everywhere but here: every other session, every remember-me
     * cookie on another device, and every connected app (SessionRevoker).
     *
     * No step-up, the same call as destroyConnectedApp: this only takes access
     * away, and it is the button an owner reaches for in a hurry. It used to ask
     * for the password, which locked passwordless accounts out of it and made it
     * a password oracle for whoever held a stolen session — unthrottled but for
     * the web backstop, and logged nowhere. The page confirms first and names
     * what ends.
     */
    public function destroyOtherSessions(Request $request, SessionRevoker $revoker): RedirectResponse
    {
        ['sessions' => $sessions, 'apps' => $apps] = $revoker->revoke($request->user(), RevocationReason::Owner, $request->session()->getId());

        $status = 'Signed out everywhere else';
        $parts = array_filter([
            $sessions > 0 ? trans_choice('{1} :count other session|[2,*] :count other sessions', $sessions) : null,
            $apps > 0 ? trans_choice('{1} :count app disconnected|[2,*] :count apps disconnected', $apps) : null,
        ]);

        return redirect()->route('settings.security')
            ->with('status', $status.($parts === [] ? '.' : ': '.implode(', ', $parts).'.'));
    }

    /**
     * Active sessions for the user, current one first. Session driver is
     * `database` outside of tests, so this reads the framework's own table.
     */
    private function sessions(Request $request): array
    {
        if (config('session.driver') !== 'database') {
            return [];
        }

        return DB::table('sessions')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('last_activity')
            ->get()
            ->map(fn ($session) => (object) [
                'device' => $this->describeAgent($session->user_agent),
                'ip_address' => $session->ip_address,
                'last_active' => Carbon::createFromTimestamp($session->last_activity)->diffForHumans(),
                'is_current' => $session->id === $request->session()->getId(),
            ])
            ->sortByDesc('is_current')
            ->values()
            ->all();
    }

    private function describeAgent(?string $userAgent): string
    {
        if (! $userAgent) {
            return 'Unknown device';
        }

        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'Firefox/') => 'Firefox',
            str_contains($userAgent, 'Chrome/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => 'Unknown browser',
        };

        $platform = match (true) {
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'iPhone') => 'iPhone',
            str_contains($userAgent, 'iPad') => 'iPad',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Mac OS X') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => 'unknown platform',
        };

        return "{$browser} on {$platform}";
    }
}
