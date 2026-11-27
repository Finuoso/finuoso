<?php

namespace App\BankSync;

use App\Models\Category;
use Carbon\CarbonInterface;

/**
 * One line of the review's "Filed automatically" section: synced rows from one
 * merchant that a confident tier filed under one category since the ledger was
 * last reviewed. Shown so a silent decision is seen at least once, and changed
 * a group at a time for the reason SuggestionGroup is — see the review
 * checkpoint in the suggestion-review rule, docs/bank-sync-rules.md.
 */
final readonly class AutoFiledGroup
{
    /**
     * @param  string  $token  what the form posts; a hash, so no id or payee travels as a field name
     * @param  string  $via  the tier that filed it: 'name' or SuggestionReview::VIA_RULE
     * @param  list<int>  $transactionIds
     */
    public function __construct(
        public string $token,
        public string $payee,
        public Category $category,
        public string $via,
        public int $count,
        public float $total,
        public CarbonInterface $latest,
        public array $transactionIds,
    ) {}

    /** How it came to be filed, in the review's own words. */
    public function reason(): string
    {
        return $this->via === SuggestionReview::VIA_RULE
            ? 'Filed by one of your payee rules'
            : 'Filed by the category your bank gave it';
    }
}
