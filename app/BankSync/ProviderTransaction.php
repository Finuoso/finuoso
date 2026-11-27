<?php

namespace App\BankSync;

use Carbon\CarbonImmutable;

/**
 * One transaction as the provider reports it, already in Finuoso's sign
 * convention (inflow positive, outflow negative) — the adapter's one piece of
 * arithmetic. Strings arrive raw; BankSyncer truncates and neutralizes them,
 * so no adapter can forget to.
 */
final readonly class ProviderTransaction
{
    public function __construct(
        public string $externalId,
        public string $accountExternalId,
        /** Null while pending; the day the bank posted it otherwise. */
        public ?CarbonImmutable $postedOn,
        public ?CarbonImmutable $transactedOn,
        public float $amount,
        public string $payee,
        public ?string $memo,
        /** The provider's own category name, if it offers one — fed to the name/alias tier. */
        public ?string $categoryHint,
        public bool $pending,
    ) {}
}
