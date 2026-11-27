<?php

namespace App\BankSync;

/**
 * One fetch()'s answer. Warnings are the provider's own non-fatal messages
 * (one institution needing re-authentication while the rest synced) — kept for
 * the connection to show, never thrown.
 */
final readonly class FetchResult
{
    /**
     * @param  list<ProviderAccount>  $accounts
     * @param  list<ProviderTransaction>  $transactions
     * @param  list<string>  $warnings
     */
    public function __construct(
        public array $accounts,
        public array $transactions,
        public array $warnings = [],
    ) {}
}
