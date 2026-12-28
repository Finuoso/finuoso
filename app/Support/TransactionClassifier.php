<?php

namespace App\Support;

use App\Enums\CashFlow;
use App\Enums\MerchantLabel;
use App\Models\Transaction;
use App\Support\Data\MerchantLexicon;

/**
 * Guesses a category from a transaction's payee and memo, for the rows the
 * confident tiers could not place.
 *
 * It sits below CategoryMatcher::resolve() on the file's category column and
 * below the user's own CategoryRuleMatcher rules, and it exists because most
 * bank exports carry no category column at all — so for a great many files
 * those two tiers never fire and everything lands Uncategorized.
 *
 * **Nothing here is ever written on.** Both tiers are inference rather than a
 * decision the user authored, so every answer lands in the preview's
 * `suggested_id` — preselected and badged, confirmed by being left alone — and
 * never in `category_id`. That is the whole of the difference between this and
 * an alias, and it is why adding this tier does not loosen resolve(). See the
 * merchant-category rule in docs/csv-import-rules.md.
 *
 * Two tiers, best first:
 *
 *  1. **The user's own history** — this merchant, filed by this user before.
 *     Nothing bundled is involved and it needs no mapping, which is why it is
 *     first: it is both the most specific evidence available and the only tier
 *     that improves on its own as the ledger fills up.
 *  2. **The bundled merchant table** — a label, resolved onto one of the user's
 *     categories through the same alias machinery every other foreign name uses.
 *     A label nothing maps to yields no suggestion, and says so.
 */
class TransactionClassifier
{
    /**
     * @param  array<string, int>  $history  merchant key => category id
     */
    public function __construct(
        private readonly CategoryMatcher $matcher,
        private readonly array $history = [],
    ) {}

    /**
     * Read the user's own settled decisions, one merchant at a time.
     *
     * A merchant filed under two different categories is a tie, and a tie is
     * refused rather than broken — the rule CategoryMatcher::suggest() already
     * follows, for the same reason: guessing between two answers the user has
     * actually given is worse than asking.
     *
     * Only categorized rows count. An Uncategorized transaction records no
     * decision, and counting it would let a merchant the user has never placed
     * outvote one they have.
     */
    /**
     * @return array<string, int> merchant key => category id
     */
    public static function historyFor(int $userId): array
    {
        $counts = [];
        // Plain rows, and each distinct payee read once: a phone asks for this
        // while a transaction is being typed, and a ledger is mostly repeats.
        // Counted here rather than by the database, whose collation would fold
        // together payees the normalizer tells apart.
        $keys = [];

        $rows = Transaction::query()
            ->where('user_id', $userId)
            ->whereNotNull('category_id')
            ->toBase()
            ->select(['payee', 'category_id'])
            ->cursor();

        foreach ($rows as $row) {
            $key = $keys[$row->payee] ??= MerchantNormalizer::key($row->payee);
            if ($key !== '') {
                $counts[$key][$row->category_id] = ($counts[$key][$row->category_id] ?? 0) + 1;
            }
        }

        $history = [];
        foreach ($counts as $key => $byCategory) {
            arsort($byCategory);
            $top = array_slice($byCategory, 0, 2, true);
            $categoryIds = array_keys($top);

            // Two categories used equally often for one merchant: no answer.
            if (count($top) === 2 && $top[$categoryIds[0]] === $top[$categoryIds[1]]) {
                continue;
            }

            $history[$key] = (int) $categoryIds[0];
        }

        return $history;
    }

    public static function forUser(int $userId, CategoryMatcher $matcher): self
    {
        return new self($matcher, self::historyFor($userId));
    }

    /**
     * The best guess for one row, or null when neither tier has an opinion.
     *
     * $amount is the row's signed amount, which is what lets an Income label be
     * held back on money going *out* — see the direction guard below.
     */
    public function suggest(string $payee, ?string $memo, float $amount): ?MerchantSuggestion
    {
        $key = MerchantNormalizer::key($payee, $memo);
        if ($key === '') {
            return null;
        }

        // **The payment-app tier.** Money sent to a person through Zelle, Venmo
        // or Cash App says who was paid and nothing about what for — rent, a
        // dinner split, a gift — so neither the bundled table nor a guess of
        // Transfer is honest; the row is left for the user. Their own history
        // still answers for a recipient they have filed before, because the key
        // keeps the recipient's name. A descriptor naming nobody is the one
        // exception: its key is the app itself, and one past choice would
        // otherwise be painted onto every payment the app ever makes.
        // Money arriving is untouched: the table's Income answers for
        // "zelle payment from" and the cashouts are right.
        $peer = $amount < 0 && MerchantNormalizer::isPeerPayment($payee, $memo);

        if ($peer && MerchantNormalizer::peerRecipient($payee, $memo) === '') {
            return new MerchantSuggestion(null, null, MerchantSuggestion::VIA_PEER);
        }

        if (isset($this->history[$key])) {
            return new MerchantSuggestion($this->history[$key], null, MerchantSuggestion::VIA_HISTORY);
        }

        if ($peer) {
            return new MerchantSuggestion(null, null, MerchantSuggestion::VIA_PEER);
        }

        // A payment to a credit card is a move between the user's own accounts.
        // The bundled table calls it a Transfer, which used to land on "Transfer
        // to Savings"; only their own filing says where they want it.
        if (MerchantNormalizer::isCardPayment($payee, $memo)) {
            return null;
        }

        $label = $this->lookUpLabel($payee, $memo);
        if ($label === null) {
            return null;
        }

        // **The direction guard.** Money leaving the account is never income,
        // whatever the descriptor looks like, and a paycheck offered against a
        // grocery run is the most visible way this tier can be wrong. It is
        // deliberately one-sided: the mirror case — an expense label on money
        // arriving — is an ordinary refund, and withholding those would throw
        // away correct answers to prevent nothing.
        if ($label->cashFlow() === CashFlow::Income && $amount < 0) {
            return null;
        }

        // A mapping the user authored resolves the label outright. Failing that,
        // ask whether the label and one of their categories simply mean the same
        // thing — which is what lets someone whose category is called "Dining
        // Out" get suggestions for a Restaurants merchant without ever having
        // mapped anything.
        //
        // **Only a concept answer is accepted here, never a fuzzy one.** The
        // label vocabulary is closed and small, so a spelling coincidence
        // between one of seventeen fixed strings and a user's category name is
        // not evidence about the payee — it is noise this tier would be
        // laundering into a suggestion. Anything that should match belongs in
        // CategorySynonyms instead, where it can be argued with.
        $categoryId = $this->matcher->resolve($label->value)?->id;
        $via = MerchantSuggestion::VIA_MERCHANT;

        if ($categoryId === null && $this->matcher->suggestTierFor($label->value) === 'concept') {
            $categoryId = $this->matcher->suggest($label->value)?->id;
            $via = MerchantSuggestion::VIA_MERCHANT_CONCEPT;
        }

        return new MerchantSuggestion($categoryId, $label, $via);
    }

    /**
     * Walk the descriptor's candidate phrases longest-first, so a specific
     * merchant beats the general one it starts with — "google cloud" is a
     * subscription where a bare "google" would have to guess.
     */
    private function lookUpLabel(string $payee, ?string $memo): ?MerchantLabel
    {
        foreach (MerchantNormalizer::candidates($payee, $memo) as $phrase) {
            $label = MerchantLexicon::lookup($phrase);
            if ($label !== null) {
                return MerchantLabel::tryFrom($label);
            }
        }

        return null;
    }
}
