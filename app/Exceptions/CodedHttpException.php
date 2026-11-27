<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * An HTTP refusal that names *which* refusal it is, for the client API's error
 * envelope (`App\Support\ApiErrorEnvelope`). Thrown where a bare `abort()`
 * would leave a client nothing to branch on but the status: two different
 * 422s from one endpoint, say, or a 403 that is not a missing scope.
 *
 * It is still an ordinary HttpException, so the web app's JSON callers and
 * error pages render it exactly as they would the `abort()` it replaces —
 * only `/api/v1` responses carry the code.
 */
final class CodedHttpException extends HttpException
{
    /** @param  array<string, string>  $headers */
    public function __construct(int $status, public readonly string $errorCode, string $message, array $headers = [])
    {
        parent::__construct($status, $message, null, $headers);
    }
}
