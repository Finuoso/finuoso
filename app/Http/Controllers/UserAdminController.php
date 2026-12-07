<?php

namespace App\Http\Controllers;

use App\Enums\RevocationReason;
use App\Models\User;
use App\Services\UserSuspender;
use App\Support\AdminUserRow;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The operator's lever over an existing account: suspend, reinstate, and sign
 * out everywhere.
 *
 * Its own page and its own URL rather than a tab, the /settings/invitations and
 * /settings/status shape — this is not a preference and does not belong in the
 * shell those three tabs share.
 *
 * What this page may show about a person is bounded by App\Support\AdminUserRow
 * rather than by whatever the template happens to print. Read that class before
 * adding a column; it records why the bound exists and what it may never cross.
 */
class UserAdminController extends Controller
{
    public function __construct(private readonly UserSuspender $suspender) {}

    public function index(Request $request): View
    {
        return view('settings.users', [
            'rows' => AdminUserRow::all(
                fn (User $user) => $this->suspender->blockedBecause($user, $request->user()),
            ),
        ]);
    }

    public function suspend(Request $request, User $user): RedirectResponse
    {
        // Re-checked here and not only rendered as a disabled button. A hidden
        // control is not a control — the same reasoning GuidanceController
        // records for its 403 on a rule whose dismissible() is false.
        if ($reason = $this->suspender->blockedBecause($user, $request->user())) {
            return redirect()->route('settings.users')->withErrors(['user' => $reason]);
        }

        $this->suspender->suspend($user, $request->user());

        return redirect()->route('settings.users')
            ->with('status', "{$user->email} is suspended and has been signed out everywhere.");
    }

    public function reinstate(Request $request, User $user): RedirectResponse
    {
        $this->suspender->reinstate($user, $request->user());

        return redirect()->route('settings.users')
            ->with('status', "{$user->email} can sign in again. They will need to sign in fresh.");
    }

    public function revokeSessions(Request $request, User $user): RedirectResponse
    {
        $count = $this->suspender->revokeSessions($user, RevocationReason::Operator);

        return redirect()->route('settings.users')->with(
            'status',
            $count === 0
                ? "{$user->email} had no active sessions."
                : "Signed {$user->email} out of {$count} ".str('session')->plural($count).'.',
        );
    }
}
