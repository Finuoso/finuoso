<?php

namespace App\Support;

use App\Exceptions\CodedHttpException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Exceptions\MissingScopeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Every `/api/v1` error answers `{message, code, errors?}`: the framework's own
 * body, with a stable machine-readable `code` added and an empty `message`
 * filled from the status text. A client branches on `code` (or the status);
 * `message` is English prose and not part of the contract.
 *
 * Applied to the *finished* response (`$exceptions->respond()` in
 * bootstrap/app.php) rather than by rendering the exceptions again, so the
 * framework keeps deciding the status and the headers — `Retry-After` on a
 * 429 among them — and this only labels the result. Additive by design: the
 * fields a client could already read are untouched. The web app's JSON
 * callers never see it (`apiFetch` reads today's shapes).
 *
 * The vocabulary is part of the v1 contract (the compatibility rule in
 * docs/api-rules.md): a code may be added, never renamed.
 */
final class ApiErrorEnvelope
{
    public static function applies(Request $request, Response $response): bool
    {
        return $request->is('api/*') && $response instanceof JsonResponse && $response->getStatusCode() >= 400;
    }

    public static function label(JsonResponse $response, Throwable $e): JsonResponse
    {
        $status = $response->getStatusCode();
        $body = $response->getData(true);
        $body = is_array($body) ? $body : [];

        $body['code'] = self::code($e, $status);

        // A missing route-model binding says "No query results for model
        // [App\Models\Account] 7" — an internal class name, and a different
        // sentence per model for what a client must treat as one answer.
        if (($body['message'] ?? '') === '' || $body['code'] === 'not_found') {
            $body['message'] = Response::$statusTexts[$status] ?? 'Error';
        }

        return $response->setData($body);
    }

    /**
     * The exception handed over is the *prepared* one: the framework rewrites an
     * AuthorizationException (Passport's MissingScopeException among them) into an
     * HttpException carrying the original as its previous, so the original is
     * looked for down the chain rather than at the top.
     */
    public static function code(Throwable $e, int $status): string
    {
        $was = function (string $class) use ($e): bool {
            for ($link = $e; $link !== null; $link = $link->getPrevious()) {
                if ($link instanceof $class) {
                    return true;
                }
            }

            return false;
        };

        return match (true) {
            $e instanceof CodedHttpException => $e->errorCode,
            $e instanceof ValidationException => 'validation_failed',
            $e instanceof AuthenticationException, $status === 401 => 'unauthenticated',
            $was(MissingScopeException::class) => 'missing_scope',
            $status === 403 => 'forbidden',
            $status === 404 => 'not_found',
            $status === 405 => 'method_not_allowed',
            $status === 422 => 'unprocessable',
            $status === 426 => 'upgrade_required',
            $status === 429 => 'rate_limited',
            $status >= 500 => 'server_error',
            default => 'error',
        };
    }
}
