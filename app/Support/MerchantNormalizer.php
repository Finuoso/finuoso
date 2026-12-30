<?php

namespace App\Support;

/**
 * Reduces a bank descriptor to the merchant inside it.
 *
 * A statement line is a merchant name wrapped in noise, and the noise is what
 * makes the same shop unrecognisable twice: "PUBLIX #3611", "PUBLIX 7860
 * UNIVERSITY LN OAKLAND 94601-4574CA USA" and "PYPL*PUBLIX" are one merchant
 * written three ways. Everything here strips a layer of that wrapping so the
 * three collapse onto one key.
 *
 * The patterns are not invented: they are the eight statement formats the
 * bundled dataset is generated across — Chase ACH, Chase merchant cards, Apple
 * Card, PayPal, Capital One, Mercury and the Square/Toast/Clover point-of-sale
 * family — so the stripping and the data it is matched against agree by
 * construction. See App\Support\Data\MerchantLexicon.
 *
 * Deliberately *not* App\Support\CategoryMatcher::normalize(). That one folds
 * two category-name-shaped strings together and strips spaces outright, which
 * is right when comparing "Dining Out" to "Dining-Out" and wrong here: word
 * boundaries are the whole signal in "KROGER 7484 OAK ST", and a key with the
 * spaces taken out cannot be shortened a word at a time the way keyFor() needs.
 */
final class MerchantNormalizer
{
    /**
     * Lead-ins that name the *act* rather than the payee. Everything up to and
     * including the marker goes, because what follows is the merchant:
     * "Subscription Payment: MYFITNESSPAL" is MYFITNESSPAL.
     */
    private const LEAD_IN_MARKERS = ''
        .'payment to|payment:|payment -|transfer to|xfer to|'
        .'purchase authorized on|purchase at|recurring payment|'
        .'preapproved payment bill user payment|buyer payment|'
        .'express checkout payment|subscription payment|payment refund|'
        .'withdrawal from|deposit from|debit card purchase';

    /**
     * Applied twice, and the second pass is not belt-and-braces. A lead-in is
     * often *interrupted* by the very noise the later steps remove: Chase
     * writes "Online Transfer 00665861407 to Brokerage #######5108", where
     * "transfer" and "to" are only adjacent once the account number is gone.
     * Stripping once left "online transfer to brokerage transaction" as the
     * merchant — which is not a merchant, and which re-normalized to something
     * different from itself, so the same shop could be keyed two ways depending
     * on which noise its statement happened to carry.
     */
    private const LEAD_IN = '/^.*?\b(?:'
        .'payment to|payment:|payment -|transfer to|xfer to|'
        .'purchase authorized on|purchase at|recurring payment|'
        .'preapproved payment bill user payment|buyer payment|'
        .'express checkout payment|subscription payment|payment refund|'
        .self::LEAD_IN_MARKERS
        .')\s*[:\-]?\s+/u';

    /**
     * The same markers over text that has already been cleaned, and **greedy**
     * where the first pass is lazy: taking the last marker rather than the
     * first is what makes a second application a no-op, so the key a descriptor
     * produces is the same however many times it is normalized.
     */
    private const LEAD_IN_CLEAN = '/^.*\b(?:'.self::LEAD_IN_MARKERS.')\s+/u';

    /**
     * Payment processors that prefix the merchant with their own branding.
     * "PYPL*THE ORDINARY" and "SQ *BLUE BOTTLE" are the merchant, not PayPal
     * and not Square.
     */
    private const PROCESSOR = '/^(?:'
        .'pypl|pp|paypal|sq|tst|toast|clover|sp|par|ib|pos|dd|ec|chk'
        .')\s*\*+\s*/u';

    /** The same thing where the separator is a space: "GOOGLE *PEACOCK". */
    private const PROCESSOR_WORD = '/^(?:google|apple|paypal|venmo|square|amzn|amazon)\s*\*+\s*/u';

    /**
     * Trailing reference blocks. A batch id carries no meaning about the
     * merchant and is different on every line, which is exactly what stops two
     * charges from the same payee looking alike.
     */
    private const REFERENCE = '/\b(?:ppd|web|ccd|arc|tel|edi|ent)\s*id:?.*$/u';

    /**
     * A trailing US address, in the shapes the formats actually emit —
     * "OAK ST QUEENS11101 NY USA", "SAN FRANCISCO 94102-2880CA USA",
     * "8476 BROADWAY DR MINNEAPOLIS55401 MN USA". The ZIP is the anchor: it is
     * the one component that is always present and always shaped the same, and
     * it may be jammed against either the city before it or the state after it.
     */
    private const ADDRESS = '/\s+\S*\d{5}(?:-\d{4})?\s*[a-z]{2}\s*(?:usa)?\s*$/u';

    /** A bare trailing state + USA, for lines whose ZIP was already taken off. */
    private const TRAILING_STATE = '/\s+[a-z]{2}\s+usa\s*$/u';

    /** Store numbers: "#3611", "# 3611", and a bare digit run between words. */
    private const STORE_NUMBER = '/\s*#\s*\d+/u';

    /**
     * Auth codes glued to the merchant with an asterisk —
     * "CRUNCH FITNESS*LNSFTH3VOOM". Kept separate from PROCESSOR because it
     * trails rather than leads, and because the give-away is that the tail
     * carries digits.
     */
    private const AUTH_CODE = '/\*+[a-z0-9]*\d[a-z0-9]*\s*$/u';

    /** Trailing qualifiers a format appends to its own lines. */
    private const QUALIFIER = '/[;,]\s*(?:subscription|recurring|installment|pending)\s*$/u';

    /**
     * Person-to-person payment apps, recognised on the descriptor's own words
     * before anything is stripped — the lead-in strip is exactly what turns
     * "ZELLE PAYMENT TO ANDREW SMITH" into a bare name.
     */
    private const PEER_RAIL = '/\b(?:zelle|venmo|cash\s?app|square\s+cash|apple\s+cash)\b/u';

    /**
     * Words a payment-app descriptor is made of when it names nobody — "VENMO
     * PAYMENT 1023456789 WEB ID: 3264681992" keys to `venmo payment`. What is
     * left of a key once these go is the recipient, if the bank wrote one.
     */
    private const PEER_WORDS = ['zelle', 'venmo', 'cash', 'app', 'cashapp', 'square', 'apple',
        'payment', 'payments', 'transfer', 'sent', 'send', 'to', 'from', 'p2p', 'online', 'mobile',
        'debit', 'credit', 'withdrawal', 'web', 'id', 'conf', 'confirmation'];

    /**
     * A payment made *to* a credit card, in the words its two sides use:
     * "AUTOMATIC PAYMENT - THANK" on the card, "CREDIT CARD 3333 PAYMENT" or
     * "CHASE CREDIT CRD AUTOPAY" on the account it came from. Only what a bank
     * writes between the two words may sit there, so a purchase that mentions a
     * card ("CREDIT CARD PURCHASE VERIZON AUTOPAY") is not one, and neither is
     * "CREDIT CARD PAYMENT TO" somebody.
     */
    private const CARD_PAYMENT = '/\bpayment\b[^\p{L}\p{N}]*(?:received\b[^\p{L}\p{N}]*)?thank(?:s|\s*you)?\b'
        .'|\bcredit\s*(?:card|crd)\b[\s\d*#x.\-]*(?:ending\s+in\s+\d+\s*)?(?:online|mobile|bill|auto(?:matic)?)?\s*'
        .'(?:payment|pymt|pmt|autopay|pay|e-?pay(?:ment)?)\b(?!\s+to\b)'
        .'|\bcrcardpmt\b/u';

    /** The words a payment goes by, "E-PAYMENT" and "MOBILE PYMT" included. */
    private const PAYMENT_WORD = '/\b(?:e-?)?(?:payments?|pymnt|pymt|pmt|pay|autopay|billpay|crcardpmt)\b/u';

    /** A card, or a bank named for the cards it issues, as a checking account's bank writes it. */
    private const CARD_WORD = '/\b(?:credit|crd|cc|cards?|cardmember|visa|mastercard|amex|american\s+express|discover'
        .'|citi|chase|capital\s+one|barclays?|barclaycard|synchrony|comenity|bank\s+of\s+america|wells\s+fargo'
        .'|u\.?s\.?\s+bank|applecard|gscard|crcardpmt)\b/u';

    /** The same banks' other business, and a purchase made with a card. */
    private const NOT_A_CARD_PAYMENT = '/\b(?:mortgage|mtg|loans?|lending|heloc|auto\s+finance|purchase|refund|payroll|insurance)\b/u';

    /**
     * The merchant key: lowercase, noise stripped, single-spaced.
     *
     * Returns '' when nothing recognisable survives, which the callers read as
     * "no opinion" rather than as a key that matches everything.
     */
    public static function key(string $payee, ?string $memo = null): string
    {
        $value = trim($payee) !== '' ? $payee : (string) $memo;
        $value = mb_strtolower(trim($value));

        // A direction prefix is ours to add, but tolerate one already present.
        $value = (string) preg_replace('/^\[(?:debit|credit)\]\s*/u', '', $value);

        // "AUTOMATIC PAYMENT -" is a lead-in before a merchant and the whole of
        // the descriptor before "THANK": stripped there, every card payment was
        // the merchant "thank", with a payee rule for THANK offered beside it.
        $cardPayment = self::isCardPayment($value);
        if (! $cardPayment) {
            $value = (string) preg_replace(self::LEAD_IN, '', $value);
        }
        $value = (string) preg_replace(self::PROCESSOR, '', $value);
        $value = (string) preg_replace(self::PROCESSOR_WORD, '', $value);
        $value = (string) preg_replace(self::REFERENCE, '', $value);
        $value = (string) preg_replace(self::QUALIFIER, '', $value);
        $value = (string) preg_replace(self::AUTH_CODE, '', $value);
        $value = (string) preg_replace(self::ADDRESS, '', $value);
        $value = (string) preg_replace(self::TRAILING_STATE, '', $value);
        $value = (string) preg_replace(self::STORE_NUMBER, '', $value);

        // Domains: "FIRESTONE.COM" and "FIRESTONE" are one merchant. Done after
        // the address strip, which needs the dots that separate its parts.
        $value = (string) preg_replace('/\.(?:com|net|org|co|io|gov)\b/u', '', $value);

        // Everything that is punctuation becomes a boundary.
        $value = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value);

        // A standalone digit run is a store or terminal number and carries
        // nothing — but only at three digits or more. Shorter numbers are part
        // of the name far more often than not, and taking them off turned
        // "7-ELEVEN" into "eleven" and "24 HOUR FITNESS" into "hour fitness".
        // Every store number in the source formats runs to four or five digits,
        // so the floor separates them cleanly from 5 Guys and 99 Ranch.
        $value = (string) preg_replace('/\b\d{3,}\b/u', ' ', $value);

        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        // Second lead-in pass — see LEAD_IN_CLEAN. Only now are the words of an
        // interrupted marker next to each other.
        if (! $cardPayment) {
            $value = (string) preg_replace(self::LEAD_IN_CLEAN, '', $value);
        }

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * Whether this is a payment to a credit card. It moves money between two of
     * the user's own accounts and pays for nothing itself, so no merchant names
     * its category. See TransactionClassifier::suggest().
     */
    public static function isCardPayment(string $payee, ?string $memo = null): bool
    {
        $value = mb_strtolower(trim(trim($payee) !== '' ? $payee : (string) $memo));

        return preg_match(self::CARD_PAYMENT, $value) === 1;
    }

    /**
     * Whether money leaving an ordinary account reads as a payment to a card.
     * Looser than isCardPayment(), and only for CardPaymentPairing, which also
     * has the same amount arriving on a card within days: isCardPayment()
     * decides alone, and it withholds a category, so a wrong yes there costs
     * the reader a suggestion.
     */
    public static function paysACard(string $payee, ?string $memo = null): bool
    {
        $value = mb_strtolower(trim(trim($payee) !== '' ? $payee : (string) $memo));

        return preg_match(self::NOT_A_CARD_PAYMENT, $value) !== 1
            && (preg_match(self::CARD_PAYMENT, $value) === 1
                || (preg_match(self::CARD_WORD, $value) === 1 && preg_match(self::PAYMENT_WORD, $value) === 1));
    }

    /**
     * paysACard()'s other side: whether money arriving on a card reads as a
     * payment rather than a refund. On a card's own ledger the word is enough.
     */
    public static function isPaymentReceived(string $payee, ?string $memo = null): bool
    {
        $value = mb_strtolower(trim(trim($payee) !== '' ? $payee : (string) $memo));

        return preg_match('/\brefund\b/u', $value) !== 1
            && (preg_match(self::PAYMENT_WORD, $value) === 1 || preg_match('/\bthank\s*you\b/u', $value) === 1);
    }

    /**
     * Whether this is a payment to a person through a payment app.
     *
     * Such a row says who was paid and nothing about what for, so the bundled
     * table has no business guessing at it — it carries common first names as
     * Transfer, which would file a share of the rent and a birthday present
     * alike. See TransactionClassifier::suggest().
     *
     * The app's *merchant* form — "VENMO *BLUE BOTTLE", a purchase paid through
     * the app — is a shop like any other and is not this; PROCESSOR_WORD
     * already reads it that way.
     */
    public static function isPeerPayment(string $payee, ?string $memo = null): bool
    {
        $value = mb_strtolower(trim(trim($payee) !== '' ? $payee : (string) $memo));

        return preg_match(self::PEER_RAIL, $value) === 1
            && preg_match(self::PROCESSOR_WORD, $value) !== 1;
    }

    /**
     * The person a payment-app row names, as key() words, or '' when the bank
     * wrote none. The same recipient keys the same way whichever row it is on,
     * which is what lets the user's own history — or a rule — file them.
     */
    public static function peerRecipient(string $payee, ?string $memo = null): string
    {
        $words = array_filter(
            explode(' ', self::key($payee, $memo)),
            fn (string $word) => $word !== '' && ! in_array($word, self::PEER_WORDS, true),
        );

        return implode(' ', $words);
    }

    /**
     * The key, shortened one trailing word at a time — longest first.
     *
     * This is how a lexicon keyed on "publix" matches "publix university ln
     * oakland" without the lexicon having to hold every address it ever
     * appears in. Longest-first is what keeps a specific entry ("google cloud")
     * beating a general one ("google").
     *
     * @return list<string>
     */
    public static function candidates(string $payee, ?string $memo = null): array
    {
        $words = array_values(array_filter(explode(' ', self::key($payee, $memo))));
        $candidates = [];

        for ($length = count($words); $length >= 1; $length--) {
            $candidates[] = implode(' ', array_slice($words, 0, $length));
        }

        return $candidates;
    }

    /**
     * The direction marker the bundled data is written with. The dataset
     * prefixes every description this way because one descriptor means two
     * things depending on which way the money went — "VENMO CASHOUT" is Income
     * credited and a Transfer debited — and we already parse a signed amount,
     * so stating it costs nothing and matches how the tables were built.
     */
    public static function direction(float $amount): string
    {
        return $amount >= 0 ? 'credit' : 'debit';
    }
}
