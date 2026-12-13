<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InviteAcceptController extends Controller
{
    use PasswordValidationRules;

    public function show(string $token)
    {
        $invitation = $this->invitationOrFail($token);

        if ($redirect = $this->redirectExistingUser($invitation)) {
            return $redirect;
        }

        return view('auth.invite-accept', [
            'invitation' => $invitation,
            'token' => $token,
        ]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->invitationOrFail($token);

        if ($redirect = $this->redirectExistingUser($invitation)) {
            return $redirect;
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => $this->passwordRules(),
        ]);

        $user = DB::transaction(function () use ($invitation, $data) {
            // forceCreate: neither email nor email_verified_at is fillable.
            $user = User::query()->forceCreate([
                'name' => $data['name'],
                'email' => $invitation->email, // fixed by the invitation, never user-editable
                'password' => $data['password'],
                // The invite link was mailed to this address; opening it proves inbox control.
                'email_verified_at' => now(),
            ]);

            $invitation->update(['accepted_at' => now()]);

            return $user;
        });

        // No categories are seeded, so the first-run setup is what greets them:
        // straight there, once, the way the invitation email promises. Later
        // sign-ins go to `home` like any other (the landing page rule).
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('budget.setup.start');
    }

    /**
     * "Continue with Google" from the invite page: stash the token so the
     * OAuth callback can finish the invitation, then start the OAuth flow.
     */
    public function startGoogle(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->invitationOrFail($token);

        if ($redirect = $this->redirectExistingUser($invitation)) {
            return $redirect;
        }

        $request->session()->put('invite_token', $token);

        return redirect()->route('social.redirect', 'google');
    }

    private function invitationOrFail(string $token): Invitation
    {
        return Invitation::findValidByPlainToken($token) ?? abort(404);
    }

    private function redirectExistingUser(Invitation $invitation): ?RedirectResponse
    {
        if (! User::query()->where('email', $invitation->email)->exists()) {
            return null;
        }

        return redirect()->route('login')
            ->with('status', "An account for {$invitation->email} already exists — sign in instead.");
    }
}
