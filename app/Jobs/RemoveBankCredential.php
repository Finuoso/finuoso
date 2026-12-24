<?php

namespace App\Jobs;

use App\BankSync\Exceptions\ProviderCredentialGone;
use App\BankSync\ProviderRegistry;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Tell a provider to forget a credential, and keep telling it until it has.
 * See the removal rule in docs/bank-sync-rules.md.
 *
 * A provider that bills per connection (Plaid) bills a credential it was never
 * told to forget for as long as it exists, and a removal tried once inline was
 * lost to a provider that happened to be down. So the credential travels with
 * the job, encrypted under APP_KEY with the whole payload (ShouldBeEncrypted),
 * because by the time it runs the row's own copy is wiped or the row is gone.
 *
 * Every failure is retried, not only an outage: a refused key also leaves the
 * credential billed, and the operator can fix that. A credential the provider
 * no longer has is done. Out of tries, the job fails with a sentence the
 * operator can act on, and AlertOnFailedJob mails it; `queue:retry` sends it
 * again once the cause is fixed.
 *
 * Releases rather than throws, so a caller on the sync driver (tests, a dev
 * stack without a worker) is never stopped by a provider that is down: every
 * caller is deleting something its owner asked to delete.
 */
class RemoveBankCredential implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    /** Seconds before each retry: a minute, then up to six hours, about seven hours in all. */
    private const BACKOFF = [60, 300, 900, 3600, 21600];

    /**
     * @param  array<string, mixed>  $secret
     * @param  ?int  $connectionId  for the log and the alert only; the row may already be gone
     */
    public function __construct(public string $provider, public array $secret, public ?int $connectionId = null) {}

    /**
     * Queue a removal, when there is a credential and the provider can remove
     * one. A provider with no way to (SimpleFIN) queues nothing, as before.
     *
     * @param  array<string, mixed>  $secret
     */
    public static function request(string $provider, array $secret, ?int $connectionId = null): void
    {
        $providers = app(ProviderRegistry::class);
        if ($secret === [] || ! $providers->has($provider) || ! $providers->get($provider)->capabilities()->revocable) {
            return;
        }

        static::dispatch($provider, $secret, $connectionId);
    }

    public function handle(ProviderRegistry $providers): void
    {
        try {
            $providers->get($this->provider)->revoke($this->secret);
        } catch (ProviderCredentialGone) {
            return;
        } catch (Throwable $e) {
            Log::warning('Bank credential removal failed', [
                'connection' => $this->connectionId, 'provider' => $this->provider,
                'attempt' => $this->attempts(), 'error' => $e::class,
            ]);

            if ($this->attempts() >= $this->tries) {
                $this->fail(new RuntimeException(sprintf(
                    'Could not remove bank connection %s at %s after %d tries (%s), so the provider may still bill for it. Retry the failed job once it answers.',
                    $this->connectionId === null ? '(never saved)' : "#{$this->connectionId}",
                    $this->provider, $this->tries, $e->getMessage(),
                ), previous: $e));

                return;
            }

            $this->release(self::BACKOFF[min($this->attempts(), count(self::BACKOFF)) - 1]);
        }
    }
}
