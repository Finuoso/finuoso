<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\FirstRunSetup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * /setup: create a fresh install's administrator. 404 once one exists, so a
 * claimed install does not even confirm the page was ever there. The rule is
 * App\Support\FirstRunSetup.
 */
class FirstRunSetupController extends Controller
{
    use PasswordValidationRules;

    public function show(): View
    {
        abort_unless(FirstRunSetup::isOpen(), 404);

        return view('auth.setup');
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(FirstRunSetup::isOpen(), 404);

        // Lowercased before validating, as Fortify's CanonicalizeUsername does at
        // /login: User stores the address lowercase, so `unique` has to compare
        // the stored form, or a mixed-case copy of an existing address passes
        // here and fails on the unique index instead.
        if ($request->has('email')) {
            $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        }

        $data = $request->validate([
            'setup_code' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if (! FirstRunSetup::matches((string) $value)) {
                    $fail('That is not this install\'s setup code. Run docker compose logs release to see it.');
                }
            }],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => $this->passwordRules(),
        ]);

        $user = DB::transaction(function () use ($data) {
            // Asked again inside the transaction: two posts carrying the code could
            // both have passed the check above, and only one may become the owner.
            abort_unless(FirstRunSetup::isOpen(), 404);

            // forceCreate: neither email nor is_admin is fillable. Not
            // email_verified_at: nothing here proved the address, and nothing in
            // the app requires a verified one.
            return User::query()->forceCreate([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'is_admin' => true,
            ]);
        });

        Log::channel('auth')->notice('First-run setup: administrator created', [
            'user_id' => $user->id,
            'ip' => $request->ip(),
        ]);

        // Like an invitee, the owner starts with nothing, and goes straight to
        // the first-run setup once (InviteAcceptController::store).
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('budget.setup.start');
    }
}
