<?php

namespace App\Services\Passport;

use App\Services\RefreshRetries;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Passport\Bridge\AccessTokenRepository as BridgeAccessTokenRepository;

/**
 * Passport's access tokens, noticing the first time each one is used: that is
 * what ends the retry its refresh token was still good for
 * (App\Services\RefreshRetries). Bound over the parent in AppServiceProvider.
 *
 * Here rather than in a middleware because every bearer token on either door is
 * checked through this one method. A door added without that middleware would
 * leave its spent refresh tokens alive for their whole lifetime.
 */
class AccessTokenRepository extends BridgeAccessTokenRepository
{
    public function __construct(Dispatcher $events, private readonly RefreshRetries $retries)
    {
        parent::__construct($events);
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        if (parent::isAccessTokenRevoked($tokenId)) {
            return true;
        }

        $this->retries->confirm($tokenId);

        return false;
    }
}
