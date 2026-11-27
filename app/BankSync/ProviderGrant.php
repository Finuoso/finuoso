<?php

namespace App\BankSync;

/**
 * What a successful claim yields: the long-lived credential, opaque to
 * everything but the adapter that issued it, and a name to show the user.
 */
final readonly class ProviderGrant
{
    /**
     * @param  array<string, mixed>  $secret
     */
    public function __construct(
        public array $secret,
        public ?string $label = null,
    ) {}
}
