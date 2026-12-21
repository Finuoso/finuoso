<?php

namespace App\Http\Controllers;

use App\Services\UserAccountDeleter;
use App\Services\UserDataExportService;
use App\Services\UserDataRestorer;
use App\Support\UserDataManifest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Settings → Your data: take a copy, or close the account.
 *
 * The two live on one screen because they are one decision made in two steps —
 * somebody closing an account almost always wants the data first, and putting
 * the export anywhere else makes leaving feel like a trap. Bringing a copy back
 * is the same screen's third card, served by UserDataRestoreController.
 */
class UserDataController extends Controller
{
    public function index(Request $request, UserAccountDeleter $deleter, UserDataRestorer $restorer): View
    {
        return view('settings.data', [
            'sections' => array_keys(UserDataManifest::queries($request->user())),
            'blockedBecause' => $deleter->blockedBecause($request->user()),
            'restoreBlockedBecause' => $restorer->blockedBecause($request->user()),
        ]);
    }

    public function exportCsv(Request $request, UserDataExportService $export)
    {
        return $export->csvArchive($request->user());
    }

    public function exportJson(Request $request, UserDataExportService $export)
    {
        return $export->json($request->user());
    }

    public function destroy(Request $request, UserAccountDeleter $deleter): RedirectResponse
    {
        // Typing the address is the confirmation. A checkbox or an "are you
        // sure" is the same click twice; this is the one destructive action in
        // the app with nothing behind it, so it asks for something a
        // misdirected click cannot produce.
        $request->validate([
            'email' => ['required', 'string', 'in:'.$request->user()->email],
        ], [
            'email.in' => 'That is not the email address on this account.',
        ]);

        $user = $request->user();

        if ($reason = $deleter->blockedBecause($user)) {
            return back()->withErrors(['email' => $reason]);
        }

        // Sign out *before* deleting, so the session this request is running in
        // is torn down cleanly rather than left pointing at a row that is about
        // to disappear.
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $deleter->delete($user);

        return redirect()->route('login')
            ->with('status', 'Your account and everything in it have been deleted.');
    }
}
