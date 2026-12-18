<?php

namespace Tests\Unit;

use App\BankSync\BankConsentTerms;
use App\BankSync\ProviderCapabilities;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The consent wording and its record (the consent rule in
 * docs/bank-sync-rules.md). A record names the wording by version and hash,
 * so a change to any word must come with a new version.
 */
class BankConsentTermsTest extends TestCase
{
    /**
     * Fails on any change to the wording. When it does, bump
     * BankConsentTerms::VERSION and put the new hash here: every connection is
     * then asked again at its next Reconnect, and older records keep naming
     * the words they agreed to.
     */
    public function test_the_wording_is_pinned_to_its_version(): void
    {
        $this->assertSame(2, BankConsentTerms::VERSION);
        $this->assertSame('065bb4e344acc89ff351a5fccaa205f377cd5ab9df7fd330d4db94a0bc462830', (new BankConsentTerms)->hash(new FakeBankProvider));
    }

    /** Schedule 1 §1(a): the data, its use and storage, who else handles it, how to revoke, and an express acceptance. */
    public function test_the_wording_covers_what_plaids_addendum_asks_for(): void
    {
        $text = (new BankConsentTerms)->text(new FakeBankProvider);

        foreach (['What Finuoso receives', 'What Finuoso does with it', 'Where it is kept', 'Who else handles it', 'How to stop', 'By agreeing'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->assertStringContainsString('Your bank login goes to Fake Bank, never to Finuoso.', $text);
        $this->assertStringContainsString('never sells your data', $text);
    }

    public function test_how_to_stop_follows_whether_the_provider_can_be_told(): void
    {
        $terms = new BankConsentTerms;
        $revocable = new FakeBankProvider(new ProviderCapabilities(pending: true, maxWindowDays: 90, maxHistoryDays: 90, minIntervalMinutes: 0, revocable: true));
        $not = new FakeBankProvider(new ProviderCapabilities(pending: true, maxWindowDays: 90, maxHistoryDays: 90, minIntervalMinutes: 0, revocable: false));

        $this->assertStringContainsString('asks Fake Bank to end the connection', $terms->text($revocable));
        $this->assertStringContainsString('so end it there as well', $terms->text($not));
        $this->assertNotSame($terms->hash($revocable), $terms->hash($not));
    }
}
