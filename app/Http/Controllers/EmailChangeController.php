<?php

namespace App\Http\Controllers;

use App\Models\EmailChange;
use App\Services\EmailChanger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Settings → Security's Email address card: ask for a change, cancel it, and
 * confirm it from the link mailed to the new address. App\Services\EmailChanger
 * is the writer; see the email-change rule in docs/user-accounts.md.
 */
class EmailChangeController extends Controller
{
    /** What the card says after a request, whether or not a link went out. */
    public const SENT = 'If that address can receive email, a confirmation link is on its way. Open it while signed in here to finish.';

    public function __construct(private readonly EmailChanger $changer) {}

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['email' => EmailChanger::normalize((string) $request->input('email'))]);

        $validated = $request->validateWithBag('updateEmail', [
            'email' => [
                'required', 'string', 'email', 'max:255',
                Rule::notIn([mb_strtolower($request->user()->email)]),
            ],
        ], [
            'email.not_in' => 'That is already your email address.',
        ]);

        $this->changer->request($request->user(), $validated['email']);

        return redirect()->route('settings.security')->with('status', self::SENT);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->changer->cancel($request->user());

        return redirect()->route('settings.security')->with('status', 'Email change cancelled.');
    }

    /**
     * The page the emailed link opens. It only asks: mail scanners fetch links
     * before the reader does, so a GET that changed the address would let one.
     */
    public function show(Request $request, string $token): View|RedirectResponse
    {
        $change = $this->pending($request, $token);

        return $change === null ? $this->unusable() : view('settings.email-confirm', [
            'change' => $change,
            'token' => $token,
        ]);
    }

    public function update(Request $request, string $token): RedirectResponse
    {
        $change = $this->pending($request, $token);

        if ($change === null) {
            return $this->unusable();
        }

        if (! $this->changer->confirm($request->user(), $change)) {
            return redirect()->route('settings.security')
                ->withErrors(['email' => 'That address now belongs to another account, so your email was not changed.'], 'updateEmail');
        }

        return redirect()->route('settings.security')->with('status', "Your email address is now {$request->user()->email}.");
    }

    /** The signed-in user's own valid change for this token; anyone else's reads as unusable. */
    private function pending(Request $request, string $token): ?EmailChange
    {
        $change = EmailChange::findValidByPlainToken($token);

        return $change?->user_id === $request->user()->id ? $change : null;
    }

    private function unusable(): RedirectResponse
    {
        return redirect()->route('settings.security')->withErrors([
            'email' => 'That confirmation link has expired, was replaced by a newer one, or belongs to a different account. Ask for a new one here.',
        ], 'updateEmail');
    }
}
