<?php

namespace App\BankSync;

use App\Models\Category;
use Carbon\CarbonInterface;

/**
 * One line of the review's "Remember these?" section: a merchant this ledger
 * has filed under one category, by hand or by a file, often enough to be a
 * habit rather than a one-off, and that no rule of the user's yet holds.
 * Remember writes the rule; see the remember-proposals half of the
 * suggestion-review rule in docs/bank-sync-rules.md.
 *
 * @see SuggestionReview::proposals()
 */
final readonly class RememberProposal
{
    /**
     * @param  string  $token  what the form posts; a hash, so no payee travels as a field name
     * @param  string  $pattern  the rule it would write; in every one of the merchant's descriptors
     * @param  int  $filed  rows already under $category
     * @param  int  $months  distinct calendar months those rows fall in
     * @param  list<int>  $waiting  the merchant's rows still awaiting a category, filed by Remember too
     */
    public function __construct(
        public string $token,
        public string $merchantKey,
        public string $pattern,
        public Category $category,
        public int $filed,
        public int $months,
        public CarbonInterface $latest,
        public array $waiting,
    ) {}
}
