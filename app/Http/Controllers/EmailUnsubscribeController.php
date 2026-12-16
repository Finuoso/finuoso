<?php

namespace App\Http\Controllers;

use App\Enums\EmailList;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The link at the foot of every email a user can stop: the unsubscribe rule in
 * docs/architecture.md.
 *
 * **Opening the link writes nothing.** Outlook's Safe Links, Gmail's prefetch and
 * corporate mail scanners open every link in a message, so an unsubscribe on GET
 * would quietly turn the emails off for every reader behind one of them. The GET
 * draws a page with one button; the POST is the write. A mail client's own
 * Unsubscribe button (RFC 8058's `List-Unsubscribe-Post`) posts here directly,
 * which is safe because no scanner sends that POST.
 *
 * **No sign-in, no CSRF token.** The signature is the proof, and a mail
 * provider's one-click POST has no session to carry a token from, so the route is
 * exempt from the forgery check in bootstrap/app.php. The signature is checked
 * here rather than by the `signed` middleware so a bad link gets a page pointing
 * at Settings instead of a bare 403.
 */
class EmailUnsubscribeController extends Controller
{
    public function show(Request $request, int $user, EmailList $list): Response
    {
        $owner = $this->owner($request, $user);
        if ($owner === null) {
            return $this->invalid();
        }

        return response()->view('email.unsubscribe', [
            'list' => $list,
            'action' => $request->getRequestUri(),
            'subscribed' => (bool) $owner->settings->{$list->column()},
            'done' => null,
        ]);
    }

    /**
     * `resubscribe=1` undoes a click made by mistake; anything else, including
     * the `List-Unsubscribe=One-Click` body a mail client sends, unsubscribes.
     */
    public function update(Request $request, int $user, EmailList $list): Response
    {
        $owner = $this->owner($request, $user);
        if ($owner === null) {
            return $this->invalid();
        }

        $subscribe = $request->boolean('resubscribe');

        // firstOrNew as SettingsController::updateGeneral does it, with the owner
        // forced: nobody is signed in, so BelongsToUser's creating hook has no
        // CurrentUser to fill it from.
        $settings = UserSetting::query()->firstOrNew(['user_id' => $owner->getKey()]);
        if (! $settings->exists) {
            $settings->forceFill(['user_id' => $owner->getKey()]);
        }
        $settings->{$list->column()} = $subscribe;
        $settings->save();

        return response()->view('email.unsubscribe', [
            'list' => $list,
            'action' => $request->getRequestUri(),
            'subscribed' => $subscribe,
            'done' => $subscribe ? 'resubscribed' : 'unsubscribed',
        ]);
    }

    private function owner(Request $request, int $user): ?User
    {
        return $request->hasValidRelativeSignature() ? User::query()->find($user) : null;
    }

    private function invalid(): Response
    {
        return response()->view('email.unsubscribe-invalid', [], 403);
    }
}
