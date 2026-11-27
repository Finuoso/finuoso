<?php

namespace App\BankSync;

/**
 * What a provider can and cannot do, stated so the sync engine adapts to it
 * rather than assuming one provider's limits are everyone's.
 */
final readonly class ProviderCapabilities
{
    public function __construct(
        /** Whether the provider reports not-yet-posted transactions at all. */
        public bool $pending,
        /** The widest date range one fetch() may ask for. */
        public int $maxWindowDays,
        /** How far back the provider will go on a first sync. */
        public int $maxHistoryDays,
        /** The shortest gap between two syncs of one connection the provider tolerates. */
        public int $minIntervalMinutes,
        /** Whether revoke() can actually revoke anything. */
        public bool $revocable,
    ) {}
}
