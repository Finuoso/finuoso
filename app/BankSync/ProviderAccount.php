<?php

namespace App\BankSync;

use App\Enums\AccountType;
use Carbon\CarbonImmutable;

/**
 * One account as the provider reports it. `externalId` is the provider's own
 * opaque id — never an account number; see the data-minimization item in
 * the hosting operator's hardening checklist.
 */
final readonly class ProviderAccount
{
    public function __construct(
        public string $externalId,
        public string $name,
        public ?string $institution,
        public string $currency,
        public ?float $balance,
        public ?float $availableBalance,
        public ?CarbonImmutable $balanceAsOf,
        /**
         * The provider's own non-fatal message about this one account — its
         * bank needs signing in to again, say — in the owner's words. Kept on
         * the feed so the card can say which account is affected.
         */
        public ?string $warning = null,
        /**
         * What kind of account the provider says this is, already in our terms;
         * null when it does not say, and then a new ledger's type is read from
         * the name (AccountType::guessFromName()).
         */
        public ?AccountType $type = null,
    ) {}
}
