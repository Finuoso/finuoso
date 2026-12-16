<?php

namespace App\Support;

/**
 * What to prefill a new category rule's pattern with, given the descriptor the
 * user is looking at on the import preview.
 *
 * A rule matches by literal case-insensitive containment (see
 * App\Support\CategoryRuleMatcher), so the one property this must guarantee is
 * that whatever it returns **still matches the row it was derived from**. That
 * rules out handing back MerchantNormalizer::key() unchanged: the key turns
 * every punctuation run into a space, so "7-ELEVEN 33812" normalizes to
 * "7 eleven", which is not a substring of the payee and would produce a rule
 * that fails on the very row that authored it.
 *
 * So the key is used as a *proposal* and then verified against the payee, and
 * what is returned is a slice of the payee itself — which also preserves the
 * descriptor's own casing, so the field reads "AMAZON" rather than "amazon".
 *
 * This is a suggestion in an editable field, not a decision. shared() does the
 * same for several descriptors at once (a suggestion-review line, a ledger
 * selection); offering a rule without the user asking stays out of scope
 * (see ROADMAP).
 */
final class RulePattern
{
    /**
     * Below this many characters a pattern matches far too much to be useful.
     * "7-ELEVEN 33812" reduces to the candidates "7 eleven" and "7"; the first
     * is not in the payee and the second would claim every row with a 7 in it.
     */
    private const MIN_LENGTH = 3;

    /** The pattern column's width. */
    private const MAX_LENGTH = 100;

    /** A trailing store or terminal number: "#3611", or a bare 3+ digit run. */
    private const TRAILING_NUMBER = '/(?:\s*#\s*\d+|\s+\d{3,})\s*$/u';

    public static function forPayee(string $payee): string
    {
        $payee = trim($payee);

        if ($payee === '') {
            return '';
        }

        $candidates = self::candidates($payee);

        if ($candidates !== []) {
            return $candidates[0];
        }

        // Nothing the normalizer proposed survives in the descriptor as
        // written. Fall back to the payee with only the noise that can be
        // taken off *without* rewriting it — which keeps the guarantee.
        $trimmed = trim((string) preg_replace(self::TRAILING_NUMBER, '', $payee));

        return mb_substr($trimmed !== '' ? $trimmed : $payee, 0, self::MAX_LENGTH);
    }

    /**
     * Every pattern the normalizer proposes that is genuinely present in the
     * descriptor, as a slice of it, most specific first. Empty when none is,
     * and then forPayee() falls back to the descriptor itself.
     *
     * MerchantNormalizer::candidates() is already longest-first, so the order
     * carries over. A payment-app row proposes its **recipient** first. The
     * classifier leaves those rows unguessed precisely so a rule can file a
     * person (see TransactionClassifier::suggest()), and the merchant walk
     * would otherwise stop at the app — "CASH APP*JANE DOE*" yields
     * "CASH APP", a rule that files every Cash App payment one way.
     *
     * Each candidate is found **word by word, with any punctuation between
     * the words**, never as a literal string. The key turns every punctuation
     * run into a space, so "trader joe s" is not a substring of
     * "TRADER JOE'S" — a literal search walked the candidates down to
     * "TRADER JOE", and "WAL-MART" down to "WAL", a rule that also files
     * Walgreens. The slice runs from the first word to the last, so the
     * punctuation inside it is the descriptor's own and it still matches.
     *
     * @return list<string>
     */
    public static function candidates(string $payee): array
    {
        $payee = trim($payee);

        if ($payee === '') {
            return [];
        }

        $proposals = MerchantNormalizer::candidates($payee);

        if (MerchantNormalizer::isPeerPayment($payee)) {
            $recipient = MerchantNormalizer::peerRecipient($payee);
            if ($recipient !== '') {
                array_unshift($proposals, $recipient);
            }
        }

        $found = [];
        foreach ($proposals as $proposal) {
            if (mb_strlen($proposal) < self::MIN_LENGTH) {
                continue;
            }

            $slice = self::locate($payee, $proposal);

            if ($slice !== null && mb_strlen($slice) >= self::MIN_LENGTH) {
                // Truncating a substring leaves a substring, so the capped
                // form still matches the row it came from.
                $found[] = mb_substr($slice, 0, self::MAX_LENGTH);
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * One pattern that every descriptor contains, or null.
     *
     * forPayee() guarantees a pattern matches the row it came from; a group
     * needs the same guarantee for *every* row, so every proposal from every
     * descriptor is checked against all of them and the longest that survives
     * wins: `SHELL OIL` for `SHELL OIL 5721` and `SHELL OIL 1180`,
     * `TRADER JOE'S` for `TRADER JOE'S #552` and `Trader Joe's #101`. Every
     * proposal is pooled, not just each descriptor's best, because the best is
     * its most specific form and two descriptors of one merchant can spell that
     * form differently. Null rather than a guess when none survives, and then no
     * rule is offered.
     *
     * @param  list<string>  $payees
     */
    public static function shared(array $payees): ?string
    {
        $payees = array_values(array_unique(array_map('trim', $payees)));
        if ($payees === [] || in_array('', $payees, true)) {
            return null;
        }

        $proposals = [];
        foreach ($payees as $payee) {
            foreach ([...self::candidates($payee), self::forPayee($payee)] as $proposal) {
                $proposals[mb_strtolower($proposal)] ??= $proposal;
            }
        }
        $proposals = array_values($proposals);
        usort($proposals, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        foreach ($proposals as $pattern) {
            if (mb_strlen($pattern) < self::MIN_LENGTH) {
                continue;
            }
            foreach ($payees as $payee) {
                if (mb_stripos($payee, $pattern) === false) {
                    continue 2;
                }
            }

            return $pattern;
        }

        return null;
    }

    /** The stretch of the payee that spells these key words, or null. */
    private static function locate(string $payee, string $proposal): ?string
    {
        $words = array_map(fn (string $w) => preg_quote($w, '/'), explode(' ', $proposal));
        $pattern = '/'.implode('[^\\p{L}\\p{N}]+', $words).'/iu';

        return preg_match($pattern, $payee, $match) === 1 ? $match[0] : null;
    }
}
