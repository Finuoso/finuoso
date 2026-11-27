<?php

namespace App\Http\Controllers;

use App\Services\ConnectedApps;
use App\Support\RecentAuthentication;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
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
            'sessions' => $this->sessions($request),
            'socialIdentities' => $user->socialIdentities()->orderBy('provider')->get(),
            'passkeys' => $user->passkeys()->latest()->get(),
            'connectedApps' => $this->connectedApps->forUser($user),
        ]);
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
     * Sign out every session except the current one. Requires the account
     * password; passwordless accounts must set one first (the page says so).
     */
    public function destroyOtherSessions(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string', 'current_password:web']]);

        Auth::logoutOtherDevices($request->password);

        DB::table('sessions')
            ->where('user_id', $request->user()->id)
            ->where('id', '!=', $request->session()->getId())
            ->delete();

        return redirect()->route('settings.security')->with('status', 'Other sessions signed out.');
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
