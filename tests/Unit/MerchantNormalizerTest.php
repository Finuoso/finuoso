<?php

namespace Tests\Unit;

use App\Support\MerchantNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One case per statement format the bundled dataset is generated across, plus
 * the two brand-number regressions. These are the shapes the lexicon was mined
 * through, so a change here silently changes what the table can match.
 */
class MerchantNormalizerTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function descriptors(): array
    {
        return [
            'bare merchant' => ['VALERO', 'valero'],
            'store number' => ['PUBLIX #3611', 'publix'],
            'chase card with address' => [
                'KROGER 7484 OAK ST QUEENS11101 NY USA', 'kroger oak st',
            ],
            'address with zip+4 jammed to state' => [
                'ALDI 9963 ELM WAY SAN FRANCISCO 94102-2880CA USA', 'aldi elm way san francisco',
            ],
            'ach reference block' => [
                'NORTHWESTERN MUTUALEFT PYMT PPD ID: 9901629141', 'northwestern mutualeft pymt',
            ],
            'paypal processor prefix' => ['PYPL*THE ORDINARY', 'the ordinary'],
            'pp processor prefix' => ['PP*APPLE.COM/BILL', 'apple bill'],
            'google star prefix' => ['GOOGLE *TWITTER BLUE', 'twitter blue'],
            'lead-in phrase' => ['Subscription Payment: MYFITNESSPAL', 'myfitnesspal'],
            'lead-in with colon mid-string' => [
                'PREAPPROVED PAYMENT BILL USER PAYMENT: NORTHGATE MARKET', 'northgate market',
            ],
            'auth code suffix' => ['CRUNCH FITNESS*LNSFTH3VOOM', 'crunch fitness'],
            'trailing qualifier' => ['SPORTS CLIPS; SUBSCRIPTION', 'sports clips'],
            'domain suffix' => ['FIRESTONE.COM', 'firestone'],
            'lowercase input' => ['cardenas 9363 los angeles', 'cardenas los angeles'],

            // A number in a brand is part of the name; a store number is not.
            // Every store number in the source formats runs to four or five
            // digits, which is what the three-digit floor separates.
            'brand keeps a one-digit number' => ['7-ELEVEN', '7 eleven'],
            'brand keeps a two-digit number' => ['24 HOUR FITNESS', '24 hour fitness'],
            'brand keeps a two-digit number mid-name' => ['99 RANCH MARKET', '99 ranch market'],
        ];
    }

    #[DataProvider('descriptors')]
    public function test_it_reduces_a_descriptor_to_its_merchant(string $raw, string $expected): void
    {
        $this->assertSame($expected, MerchantNormalizer::key($raw));
    }

    /** The descriptor's lead-in is the whole of it here, so stripping it left "thank". */
    #[DataProvider('cardPayments')]
    public function test_a_payment_to_a_card_is_one_and_keeps_its_words(string $raw, string $key): void
    {
        $this->assertTrue(MerchantNormalizer::isCardPayment($raw));
        $this->assertSame($key, MerchantNormalizer::key($raw));
        // Normalizing a key again changes nothing, so one payee has one key.
        $this->assertSame($key, MerchantNormalizer::key($key));
    }

    /** @return list<array{string, string}> */
    public static function cardPayments(): array
    {
        return [
            ['AUTOMATIC PAYMENT - THANK', 'automatic payment thank'],
            ['Payment Thank You-Mobile', 'payment thank you mobile'],
            ['ONLINE PAYMENT, THANK YOU', 'online payment thank you'],
            ['MOBILE PAYMENT - THANK YOU', 'mobile payment thank you'],
            ['PAYMENT RECEIVED - THANK YOU', 'payment received thank you'],
            ['CREDIT CARD 3333 PAYMENT *//', 'credit card payment'],
            ['CHASE CREDIT CRD AUTOPAY PPD ID: 4760039224', 'chase credit crd autopay'],
            ['CREDIT CARD BILL PAYMENT', 'credit card bill payment'],
        ];
    }

    public function test_a_purchase_or_a_bill_that_mentions_a_payment_is_not_a_card_payment(): void
    {
        foreach (['AUTOMATIC PAYMENT - VERIZON', 'CREDIT CARD PURCHASE VERIZON AUTOPAY', 'CREDIT CARD PAYMENT TO CORNER GROCER',
            'MORTGAGE PAYMENT', 'ZELLE PAYMENT TO JANE DOE', 'THANK YOU BAKERY', 'CREDIT ONE STADIUM', 'PAYMENT THANKSGIVING FARMS'] as $raw) {
            $this->assertFalse(MerchantNormalizer::isCardPayment($raw), $raw);
        }
        $this->assertSame('verizon', MerchantNormalizer::key('AUTOMATIC PAYMENT - VERIZON'));
    }

    /** Wordings isCardPayment() is too strict to claim, and pairing has the other side to check against. */
    public function test_pairing_reads_a_card_payment_more_loosely(): void
    {
        foreach (['DISCOVER E-PAYMENT 4465', 'AMEX EPAYMENT ACH PMT', 'CAPITAL ONE MOBILE PYMT', 'CITI AUTOPAY PAYMENT', 'CARDMEMBER SERV WEB PYMT',
            'APPLECARD GSBANK PAYMENT', 'CHASE CREDIT CRD AUTOPAY', 'Visa payment'] as $raw) {
            $this->assertTrue(MerchantNormalizer::paysACard($raw), $raw);
        }
        foreach (['CHASE MORTGAGE PAYMENT', 'DISCOVER STUDENT LOANS PAYMENT', 'CAPITAL ONE AUTO FINANCE PYMT', 'CREDIT CARD PURCHASE VERIZON AUTOPAY',
            'CITY WATER PAYMENT', 'DISCOVER THE FOREST GIFTS', 'CARDINAL HEALTH PAYMENT'] as $raw) {
            $this->assertFalse(MerchantNormalizer::paysACard($raw), $raw);
        }
        foreach (['PAYMENT THANK YOU', 'AUTOPAY 1234', 'ELECTRONIC PYMT', 'E-PAYMENT', 'INTERNET PMT'] as $raw) {
            $this->assertTrue(MerchantNormalizer::isPaymentReceived($raw), $raw);
        }
        foreach (['CORNER GROCER', 'REFUND PAYMENT ADJUSTMENT', 'PAYLESS SHOES RETURN'] as $raw) {
            $this->assertFalse(MerchantNormalizer::isPaymentReceived($raw), $raw);
        }
    }

    public function test_it_tolerates_a_direction_prefix_already_present(): void
    {
        $this->assertSame('valero', MerchantNormalizer::key('[debit] VALERO'));
    }

    public function test_it_falls_back_to_the_memo_when_the_payee_is_blank(): void
    {
        $this->assertSame('publix', MerchantNormalizer::key('  ', 'PUBLIX #3611'));
    }

    public function test_a_descriptor_of_pure_noise_yields_no_key(): void
    {
        // Not "a key that matches everything" — the callers read '' as no opinion.
        $this->assertSame('', MerchantNormalizer::key('#4567'));
    }

    public function test_candidates_shorten_one_word_at_a_time_longest_first(): void
    {
        $this->assertSame(
            ['kroger oak st', 'kroger oak', 'kroger'],
            MerchantNormalizer::candidates('KROGER 7484 OAK ST QUEENS11101 NY USA'),
        );
    }

    public function test_direction_follows_the_sign_the_ledger_already_stores(): void
    {
        $this->assertSame('debit', MerchantNormalizer::direction(-42.00));
        $this->assertSame('credit', MerchantNormalizer::direction(1200.00));
    }
}
