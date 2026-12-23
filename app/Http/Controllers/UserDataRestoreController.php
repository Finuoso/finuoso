<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\UserDataRestorer;
use App\Support\UserClock;
use App\Support\UserDataRestoreRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

/**
 * Settings → Your data → Restore from an export: upload, review, confirm.
 *
 * The file is parked between the upload and the confirm, one per user, under
 * `imports/{id}`, where `UserAccountDeleter` already clears parked uploads. It
 * is read and checked again on every step rather than trusted from the last,
 * so the confirm restores exactly what the review showed or refuses. See the
 * restore rule in docs/user-accounts.md.
 */
class UserDataRestoreController extends Controller
{
    /** Kilobytes. Below uploads.ini's upload_max_filesize, which it explains. */
    public const MAX_KB = 10240;

    /**
     * How long a review or a restore may run. PHP's own 30 seconds is short for
     * the largest file this page takes on a slow server, and nginx stops waiting
     * at 60, so past this the reader would see its error instead of ours.
     */
    private const SECONDS = 55;

    public function upload(Request $request, UserDataRestorer $restorer): RedirectResponse
    {
        $tooBig = 'That file is larger than 10 MB, more than this page takes. Whoever runs this server can restore it with php artisan finuoso:restore-user.';

        $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_KB],
        ], [
            'file.required' => 'Choose the JSON file you exported.',
            'file.max' => $tooBig,
            'file.uploaded' => $tooBig,
        ]);

        $user = $request->user();

        if ($why = $restorer->blockedBecause($user)) {
            return back()->withErrors(['restore' => $why]);
        }

        $contents = $request->file('file')->get();

        try {
            $restorer->read($contents);
        } catch (UserDataRestoreRefused $e) {
            return back()->withErrors(['restore' => $e->getMessage()]);
        }

        Storage::put(self::parked($user), $contents);

        return redirect()->route('settings.data.restore');
    }

    public function show(Request $request, UserDataRestorer $restorer): View|RedirectResponse
    {
        self::allowTime();
        $user = $request->user();

        if (! Storage::exists(self::parked($user))) {
            return redirect()->route('settings.data');
        }

        try {
            $preview = $restorer->preview($user, $restorer->read(Storage::get(self::parked($user))));
        } catch (UserDataRestoreRefused $e) {
            Storage::delete(self::parked($user));

            return redirect()->route('settings.data')->withErrors(['restore' => $e->getMessage()]);
        }

        return view('settings.data-restore', [
            'preview' => $preview,
            'exportedOn' => $preview['exported_at'] ? UserClock::local(Carbon::parse($preview['exported_at']))->format('F j, Y') : null,
            'total' => array_sum($preview['restoring']),
        ]);
    }

    public function store(Request $request, UserDataRestorer $restorer): RedirectResponse
    {
        self::allowTime();
        $user = $request->user();

        if (! Storage::exists(self::parked($user))) {
            return $this->alreadyHere($user, $restorer) ?? redirect()->route('settings.data')
                ->withErrors(['restore' => 'That upload is no longer here. Choose the file again.']);
        }

        try {
            $counts = $restorer->restore($user, $restorer->read(Storage::get(self::parked($user))));
        } catch (UserDataRestoreRefused $e) {
            return $this->alreadyHere($user, $restorer)
                ?? redirect()->route('settings.data.restore')->withErrors(['restore' => $e->getMessage()]);
        }

        Storage::delete(self::parked($user));

        // The landing page the file chose, named directly rather than through
        // `/`: that is a redirect of its own, and the flash would be spent on
        // it. Fresh, because the restore replaced the settings row.
        return redirect()->route($user->fresh()->settings->landingRoute())->with('status', trans_choice(
            '{1} Restored one record from your export.|[2,*] Restored :count records from your export.',
            array_sum($counts),
        ));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Storage::delete(self::parked($request->user()));

        return redirect()->route('settings.data')->with('status', 'Restore cancelled. Nothing was changed.');
    }

    /**
     * The answer to a second press of Restore, which arrives once the first has
     * filled the account. It is not an error: the reader has their records.
     */
    private function alreadyHere(User $user, UserDataRestorer $restorer): ?RedirectResponse
    {
        if ($restorer->blockedBecause($user) === null) {
            return null;
        }

        Storage::delete(self::parked($user));

        return redirect()->route('settings.data')->with('status', 'This account already has records in it, so nothing was restored a second time. If you pressed Restore twice, the first one worked.');
    }

    /** Only ever longer: no limit at all, as on the console, is left alone. */
    private static function allowTime(): void
    {
        $limit = (int) ini_get('max_execution_time');

        if ($limit > 0 && $limit < self::SECONDS) {
            set_time_limit(self::SECONDS);
        }
    }

    public static function parked(User $user): string
    {
        return 'imports/'.$user->id.'/restore.json';
    }
}
