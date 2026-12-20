<?php

namespace App\Listeners;

use App\Mail\ErrorAlertMail;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells the operator when a page breaks for someone. Every 500 is written to
 * laravel.log, and nothing reads laravel.log, so before this a reader's error
 * was known only if they said so.
 *
 * Wired as a report callback in bootstrap/app.php, not as an event listener:
 * there is no event for a reported exception. The method is named report()
 * rather than handle() on purpose, because listener discovery registers any
 * handle() in this directory against its type-hint, and a Throwable is no event.
 * Only what the handler reports reaches it, so a 404, a validation failure, a
 * 419 or a refused sign-in never does: the framework's dontReport list decides
 * what counts as an error.
 *
 * Three disciplines, each from a sibling:
 * - **Log first, mail second** (AlertOnFailedJob). The handler logs the exception
 *   whatever happens here; this adds only the mail.
 * - **Never throw** (AlertOnAuthAnomaly). Nothing guards a report callback, so an
 *   exception here would replace the one being reported, and the most likely
 *   reason to be here at all is that something the mail needs is broken.
 * - **One mail per spot per cooldown, and an hourly cap across all spots.** A page
 *   that breaks breaks for everyone who opens it, so without the cooldown one bug
 *   is one mail per visit. Counted in the file cache, not the default store: on a
 *   stock install that is the database, and a database outage is the one error
 *   this must still mail about.
 *
 * HTTP requests only. A queued job's attempts are reported too, and its last one
 * already mails through AlertOnFailedJob; a console command's error is printed to
 * whoever ran it.
 */
class AlertOnError
{
    /**
     * Enough of a message to name the cause. A message can carry what a reader
     * typed, and this mail leaves the app; laravel.log has the whole of it.
     */
    private const MESSAGE_LIMIT = 500;

    public function report(Throwable $e): void
    {
        try {
            $this->alert($e);
        } catch (Throwable $failure) {
            // Log::error writes to the channel directly and never re-enters the
            // exception handler, so this cannot loop.
            Log::error('Could not send the error alert', [
                'exception' => $failure::class,
                'message' => $failure->getMessage(),
            ]);
        }
    }

    private function alert(Throwable $e): void
    {
        $to = config('finuoso.alerts.email');

        if (blank($to)) {
            return;
        }

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return;
        }

        $where = self::where($e);
        $store = Cache::store(config('finuoso.alerts.errors.cache_store'));
        $cooldown = max(1, (int) config('finuoso.alerts.errors.cooldown_minutes'));

        // Cache::add is atomic and false when the key is already there, so it is
        // both the cooldown and the check for it. Keyed by class and spot, so a
        // second bug is still heard while the first is quiet.
        if (! $store->add('error-alert-sent:'.sha1($e::class.'|'.$where), true, $cooldown * 60)) {
            return;
        }

        $limiter = new RateLimiter($store);
        $max = max(1, (int) config('finuoso.alerts.errors.max_mails_per_hour'));

        if (! $limiter->attempt('error-alert-mail', $max, fn () => true, 3600)) {
            return;
        }

        $request = request();
        $route = $request?->route();

        Mail::to($to)->send(new ErrorAlertMail(
            appName: config('app.name'),
            appUrl: (string) config('app.url'),
            version: (string) config('finuoso.about.version'),
            exceptionClass: $e::class,
            message: self::message($e),
            where: $where,
            // The route's pattern, never the path: /invite/{token} and
            // /reset-password/{token} carry a secret in the path itself.
            request: $route ? $request->method().' /'.ltrim($route->uri(), '/') : null,
            userId: $request?->user()?->getAuthIdentifier(),
            cooldownMinutes: $cooldown,
            occurredAt: now()->toDayDateTimeString(),
        ));
    }

    /**
     * The first frame in the app's own code, relative to its root. An exception
     * is usually thrown inside the framework (a QueryException from the
     * connection, an ErrorException from the view engine), and the framework's
     * line is the same for every bug, so it would fold different bugs into one
     * cooldown and name none of them.
     */
    public static function where(Throwable $e): string
    {
        $root = base_path().DIRECTORY_SEPARATOR;
        $frames = [['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()];

        foreach ($frames as $frame) {
            $file = $frame['file'] ?? null;

            if ($file !== null && str_starts_with($file, $root) && ! str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
                return Str::after($file, $root).':'.($frame['line'] ?? 0);
            }
        }

        return Str::after($e->getFile(), $root).':'.$e->getLine();
    }

    /**
     * A QueryException's message carries the statement with its bindings
     * substituted, and a driver's own message can quote a value ("Duplicate entry
     * 'someone@example.com'"). Both are a reader's data. The SQLSTATE and the
     * statement with its placeholders name the bug without them.
     */
    public static function message(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            $state = $e->errorInfo[0] ?? $e->getCode();
            $code = isset($e->errorInfo[1]) ? ' ('.$e->errorInfo[1].')' : '';

            return Str::limit("SQLSTATE[{$state}]{$code} in: ".$e->getSql(), self::MESSAGE_LIMIT);
        }

        return Str::limit($e->getMessage(), self::MESSAGE_LIMIT);
    }
}
