<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Parks an uploaded CSV on disk between the steps of a multi-step import and
 * hands back a UUID token that travels through the forms as a hidden field —
 * no session state to expire between upload, preview and commit.
 *
 * The using controller supplies csvUploadDir(); everything here is
 * format- and domain-agnostic, shared by the ledger and tracking imports.
 */
trait StagesCsvUploads
{
    /**
     * The current user's directory for parked uploads. Must be user-scoped:
     * that is what makes a token safe to hand out (see pathForToken).
     */
    abstract protected function csvUploadDir(): string;

    /**
     * Validate and park a freshly uploaded file, returning its token.
     */
    protected function stageUpload(Request $request): string
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ]);

        $this->throttleUploads($request);
        $this->pruneStaleUploads();
        $this->evictBeyondCap();
        $token = Str::uuid()->toString();
        $request->file('file')->storeAs($this->csvUploadDir(), $token.'.csv');

        return $token;
    }

    protected function validatedToken(Request $request): string
    {
        return $request->validate([
            'token' => ['required', 'uuid'],
        ])['token'];
    }

    protected function pathForToken(string $token): string
    {
        // Scope the parked file to the current user's own directory: a token is
        // an opaque capability, so binding it to the uploader keeps one user from
        // previewing or committing another user's in-flight file.
        $relative = $this->csvUploadDir().'/'.$token.'.csv';
        abort_unless(Storage::exists($relative), 404);

        return Storage::path($relative);
    }

    protected function discardUpload(string $token): void
    {
        Storage::delete($this->csvUploadDir().'/'.$token.'.csv');
    }

    /**
     * The upload ceiling, counted here rather than as a route throttle because
     * both preview routes are also re-posted *without* a file every time the
     * reader remaps a column or flips a sign — a route limiter would spend the
     * allowance on those clicks. Only a file that is about to land on disk
     * counts. Thrown as the framework's own ThrottleRequestsException so the
     * reader gets errors/429 and the answer is a real 429, which is what
     * RecordThrottleStrikes and the caddy-abuse jail both count.
     */
    protected function throttleUploads(Request $request): void
    {
        $key = 'csv-upload:'.($request->user()?->id ?? $request->ip());
        $max = (int) config('finuoso.limits.csv_uploads_per_minute');

        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new ThrottleRequestsException(
                'Too Many Attempts.',
                headers: ['Retry-After' => RateLimiter::availableIn($key)],
            );
        }

        RateLimiter::hit($key, 60);
    }

    /**
     * However fast uploads arrive, one user's parked directory holds at most
     * `finuoso.limits.parked_uploads` files — the oldest go first, making room
     * for the one about to be stored. A day-old sweep alone bounds *age*, not
     * *size*, and the throttle above bounds a minute, not a day.
     */
    protected function evictBeyondCap(): void
    {
        $cap = max(1, (int) config('finuoso.limits.parked_uploads'));
        $files = collect(Storage::files($this->csvUploadDir()))
            ->sortBy(fn (string $file) => Storage::lastModified($file))
            ->values();

        $files->take(max(0, $files->count() - $cap + 1))
            ->each(fn (string $file) => Storage::delete($file));
    }

    /**
     * Uploads abandoned before commit would otherwise sit on disk forever.
     * Sweep the current user's stale uploads (older than a day) opportunistically
     * whenever they start a new import.
     */
    protected function pruneStaleUploads(): void
    {
        $cutoff = now()->subDay()->getTimestamp();

        foreach (Storage::files($this->csvUploadDir()) as $file) {
            if (Storage::lastModified($file) < $cutoff) {
                Storage::delete($file);
            }
        }
    }
}
