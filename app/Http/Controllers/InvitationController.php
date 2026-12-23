<?php

namespace App\Http\Controllers;

use App\Mail\InvitationMail;
use App\Models\Invitation;
use App\Models\User;
use App\Support\UserClock;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class InvitationController extends Controller
{
    public function index(): View
    {
        return view('settings.invitations', [
            'invitations' => Invitation::query()->with('inviter')->latest()->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $email = Str::lower($data['email']);

        if (User::query()->where('email', $email)->exists()) {
            return redirect()->route('settings.invitations')
                ->withErrors(['email' => "{$email} already has an account."]);
        }

        if (Invitation::query()->valid()->where('email', $email)->exists()) {
            return redirect()->route('settings.invitations')
                ->withErrors(['email' => "{$email} already has a pending invitation."]);
        }

        [$invitation, $plainToken] = Invitation::issue($email, $request->user());
        $acceptUrl = route('invite.show', $plainToken);

        Mail::to($email)->send(new InvitationMail($invitation, $acceptUrl));

        // The mail is queued, and in dev it only goes to the log — surface the
        // link so an admin can always hand it over directly.
        return redirect()->route('settings.invitations')
            ->with('status', "Invitation for {$email} queued for delivery. It expires ".UserClock::local($invitation->expires_at)->toFormattedDateString().'.')
            ->with('inviteUrl', $acceptUrl);
    }

    public function destroy(Invitation $invitation): RedirectResponse
    {
        abort_if($invitation->accepted_at !== null, 422, 'Accepted invitations cannot be revoked.');

        $invitation->delete();

        return redirect()->route('settings.invitations')
            ->with('status', "Invitation for {$invitation->email} revoked.");
    }
}
