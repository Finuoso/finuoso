<?php

namespace App\BankSync;

use App\Models\Category;
use App\Support\MerchantSuggestion;
use Carbon\CarbonInterface;

/**
 * One line of the ledger's suggestion review: every uncategorized synced row
 * from one merchant that was offered the same category. The review answers a
 * group at a time because the question is about the merchant, not the row —
 * see the suggestion-review rule in docs/bank-sync-rules.md.
 */
final readonly class SuggestionGroup
{
    /**
     * @param  string  $token  what the form posts; a hash, so no id or payee travels as a field name
     * @param  string  $merchantKey  DismissedSuggestion::keyFor(), '' when the descriptor yields none
     * @param  string|null  $via  the tier that suggested it (a MerchantSuggestion::VIA_* or 'name'), null when not recorded
     * @param  string|null  $pattern  a rule pattern every row in the group contains, null when there is none
     * @param  list<int>  $transactionIds
     * @param  list<int>  $remoteIds
     * @param  list<int>  $waitingIds  the ledger's other uncategorized rows the ticked rule would match; filed with it
     */
    public function __construct(
        public string $token,
        public string $merchantKey,
        public string $payee,
        public Category $category,
        public ?string $via,
        public int $count,
        public float $total,
        public CarbonInterface $latest,
        public ?string $pattern,
        public array $transactionIds,
        public array $remoteIds,
        public array $waitingIds = [],
    ) {}

    /** Why this is being offered, in the review's own words. */
    public function reason(): string
    {
        return match ($this->via) {
            MerchantSuggestion::VIA_HISTORY => 'You have filed this payee here before',
            MerchantSuggestion::VIA_MERCHANT, MerchantSuggestion::VIA_MERCHANT_CONCEPT => 'A merchant Finuoso recognizes',
            'name' => 'Matches the category your bank gave it',
            SuggestionReview::VIA_RULE => 'One of your payee rules matches it',
            default => 'Suggested when it synced',
        };
    }

    /**
     * Whether "always file this payee here" starts ticked.
     *
     * Only when the user's own history made the suggestion: they have filed
     * this merchant here before and it has come up again, which is the evidence
     * that it is not a one-off. A merchant the bundled table recognized is a
     * guess being confirmed for the first time, and a rule is left for the
     * reader to ask for.
     */
    public function alwaysByDefault(): bool
    {
        return $this->pattern !== null && $this->via === MerchantSuggestion::VIA_HISTORY;
    }
}
