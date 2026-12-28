<?php

namespace Tests\Unit;

use App\Support\RulePattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RulePatternTest extends TestCase
{
    public function test_it_strips_an_auth_code_and_a_trailing_address(): void
    {
        $this->assertSame('AMAZON', RulePattern::forPayee('AMAZON.COM*A1B2C3 SEATTLE WA 98109 USA'));
    }

    public function test_it_strips_a_store_number(): void
    {
        $this->assertSame('STARBUCKS', RulePattern::forPayee('STARBUCKS #04412'));
    }

    public function test_it_keeps_the_descriptors_own_casing(): void
    {
        // The normalizer answers in lowercase; what comes back is a slice of
        // the payee, so the field reads the way the file does. It is also the
        // *longest* surviving candidate rather than the shortest — the more
        // specific pattern claims fewer rows by accident, and trimming it back
        // is one edit in a field the user is already looking at.
        $this->assertSame('Publix Super Markets', RulePattern::forPayee('Publix Super Markets 1042'));
    }

    public function test_it_keeps_a_multi_word_merchant_when_the_words_are_adjacent(): void
    {
        $this->assertSame('GOOGLE CLOUD', RulePattern::forPayee('GOOGLE CLOUD 4029'));
    }

    public function test_it_returns_the_descriptors_own_punctuation_not_the_keys_spaces(): void
    {
        // MerchantNormalizer turns the hyphen into a space, so its key is
        // "7 eleven" — which the payee does not contain. Returning it would
        // author a rule that fails on the very row that wrote it.
        $this->assertSame('7-ELEVEN', RulePattern::forPayee('7-ELEVEN 33812'));
    }

    /**
     * The key's words are found with any punctuation between them. A literal
     * search for "trader joe s" missed "TRADER JOE'S" and walked the candidates
     * down to the last word before the apostrophe — and "WAL", from WAL-MART,
     * is a rule that also files every Walgreens.
     */
    #[DataProvider('punctuated')]
    public function test_punctuation_inside_a_name_does_not_cut_the_pattern_short(string $payee, string $expected): void
    {
        $this->assertSame($expected, RulePattern::forPayee($payee));
    }

    public static function punctuated(): array
    {
        return [
            ["TRADER JOE'S #552", "TRADER JOE'S"],
            ['CHICK-FIL-A #01234', 'CHICK-FIL-A'],
            ['WAL-MART SUPERCENTER', 'WAL-MART SUPERCENTER'],
            ["BEN & JERRY'S", "BEN & JERRY'S"],
            ["SQ *JOE'S - CAFE", "JOE'S - CAFE"],
        ];
    }

    public function test_candidates_run_most_specific_first_and_each_is_in_the_payee(): void
    {
        $this->assertSame(
            ["MCDONALD'S F1234", "MCDONALD'S", 'MCDONALD'],
            RulePattern::candidates("MCDONALD'S F1234"),
        );
    }

    public function test_a_payment_app_row_proposes_its_recipient_not_the_app(): void
    {
        // A rule for "CASH APP" would file every payment the app ever makes one
        // way; the person is what makes payments to them consistent.
        $this->assertSame('JANE DOE', RulePattern::forPayee('CASH APP*JANE DOE*'));
        $this->assertSame('JANE DOE', RulePattern::forPayee('ZELLE PAYMENT TO JANE DOE 19238'));
        $this->assertSame('Bob Lee', RulePattern::forPayee('Venmo payment to Bob Lee'));
    }

    public function test_it_refuses_a_pattern_shorter_than_three_characters(): void
    {
        // "7 eleven" fails verification and its next candidate is the bare "7",
        // which would claim every row with a seven in it.
        $this->assertNotSame('7', RulePattern::forPayee('7-ELEVEN 33812'));
    }

    public function test_a_card_payment_never_proposes_the_word_thank(): void
    {
        $this->assertSame('AUTOMATIC PAYMENT - THANK', RulePattern::forPayee('AUTOMATIC PAYMENT - THANK'));
        $this->assertSame('AUTOMATIC PAYMENT - THANK', RulePattern::shared(['AUTOMATIC PAYMENT - THANK']));
        $this->assertNotContains('THANK', RulePattern::candidates('AUTOMATIC PAYMENT - THANK'));
    }

    public function test_an_empty_payee_yields_an_empty_pattern(): void
    {
        $this->assertSame('', RulePattern::forPayee('   '));
    }

    public function test_it_caps_at_the_columns_width(): void
    {
        $this->assertLessThanOrEqual(100, mb_strlen(RulePattern::forPayee(str_repeat('WIDGETCO ', 30))));
    }

    /**
     * The one property everything else rests on: a rule matches by literal
     * case-insensitive containment, so a derived pattern that is not in the
     * payee is a rule that does not fire on the row it was authored from.
     */
    #[DataProvider('payees')]
    public function test_the_pattern_always_matches_the_payee_it_came_from(string $payee): void
    {
        $pattern = RulePattern::forPayee($payee);

        $this->assertNotSame('', $pattern);
        $this->assertStringContainsStringIgnoringCase($pattern, $payee);
    }

    /**
     * shared(): one pattern in every descriptor of a group, the longest that
     * survives, or null rather than a guess. A suggestion-review line and a
     * ledger selection both lean on it.
     */
    public function test_shared_finds_the_longest_pattern_every_descriptor_contains(): void
    {
        $this->assertSame('SHELL OIL', RulePattern::shared(['SHELL OIL 5721', 'SHELL OIL 1180']));
        $this->assertSame("TRADER JOE'S", RulePattern::shared(["TRADER JOE'S #552", "Trader Joe's #101"]));
    }

    public function test_shared_of_one_descriptor_is_its_own_proposal(): void
    {
        $this->assertSame(RulePattern::forPayee('7-ELEVEN 33812'), RulePattern::shared(['7-ELEVEN 33812', '7-ELEVEN 33812']));
    }

    public function test_shared_is_null_when_nothing_survives_every_descriptor(): void
    {
        $this->assertNull(RulePattern::shared(['SHELL OIL 5721', 'CORNER GROCER']));
        $this->assertNull(RulePattern::shared([]));
        $this->assertNull(RulePattern::shared(['SHELL OIL 5721', '  ']));
    }

    public static function payees(): array
    {
        return [
            ['AMAZON.COM*A1B2C3 SEATTLE WA 98109 USA'],
            ['STARBUCKS #04412'],
            ['7-ELEVEN 33812'],
            ['SQ *BLUE BOTTLE COFFEE'],
            ['PURCHASE AUTHORIZED ON 03/14 TRADER JOES 442 PORTLAND OR'],
            ['SHELL OIL 57442136003'],
            ['NETFLIX.COM'],
            ['ACH DEBIT - CITY WATER DEPT'],
            ['24 HOUR FITNESS'],
            ['USPS PO 1234500987'],
            ['CASH APP*JANE DOE*'],
            ['ZELLE PAYMENT TO JANE DOE 19238'],
            ['VENMO PAYMENT 1023456789 WEB ID: 3264681992'],
            ["TRADER JOE'S #552"],
            ['CHICK-FIL-A #01234'],
            ["BEN & JERRY'S"],
        ];
    }
}
