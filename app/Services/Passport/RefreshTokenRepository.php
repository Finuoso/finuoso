<?php

namespace App\Services\Passport;

use App\Enums\ClientAudience;
use App\Services\RefreshRetries;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\AccessTokenRepository as BridgeAccessTokenRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository as BridgeRefreshTokenRepository;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;

/**
 * Passport's refresh tokens, with a phone's spent one still good for a retry
 * until the pair it bought is used (App\Services\RefreshRetries). An assistant's
 * is dead at once, as Passport has it. Bound over the parent in AppServiceProvider.
 *
 * The grant calls these in one order: isRefreshTokenRevoked, revokeRefreshToken,
 * persistNewRefreshToken. The last is not told which token it replaces, so the
 * second leaves it here.
 */
class RefreshTokenRepository extends BridgeRefreshTokenRepository
{
    private ?string $spent = null;

    public function __construct(
        Dispatcher $events,
        private readonly RefreshRetries $retries,
        private readonly BridgeAccessTokenRepository $accessTokens,
    ) {
        parent::__construct($events);
    }

    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return parent::isRefreshTokenRevoked($tokenId) && ! $this->retries->allows($tokenId);
    }

    public function revokeRefreshToken(string $tokenId): void
    {
        parent::revokeRefreshToken($tokenId);

        // A retry: the pair the last answer carried never arrived, so it goes
        // before its replacement is made.
        if (($unused = $this->retries->unusedPair($tokenId)) !== null) {
            DB::table('oauth_refresh_tokens')->where('access_token_id', $unused)->update(['revoked' => true]);
            $this->accessTokens->revokeAccessToken($unused);
        }

        $this->spent = $tokenId;
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        parent::persistNewRefreshToken($refreshTokenEntity);

        // Only a refresh spends a token. A code exchange never does, and must
        // not pick up one left by a refresh that failed halfway.
        // Nor does an assistant get a retry: it may refresh from several processes
        // at once, and a second one would revoke the pair the first had just stored.
        $accessToken = $refreshTokenEntity->getAccessToken();
        if ($this->spent !== null && request()->input('grant_type') === 'refresh_token'
            && ClientAudience::ofClient($accessToken->getClient()->getIdentifier()) === ClientAudience::Api) {
            $this->retries->remember($this->spent, $accessToken->getIdentifier());
        }

        $this->spent = null;
    }
}
