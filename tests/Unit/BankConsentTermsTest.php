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
        config(['finuoso.about.operator_name' => '']);

        $this->assertSame(2, BankConsentTerms::VERSION);
        $this->assertSame('1da273a643275ea9e4fae6f46e5217e62b5180a7e375eb280d4d3b9b7f98d2b6', (new BankConsentTerms)->hash(new FakeBankProvider));
    }

    /** Whoever runs the server receives the data, so the wording names them; blank leaves no gap. */
    public function test_the_wording_names_the_operator_when_there_is_one(): void
    {
        $terms = new BankConsentTerms;
        config(['finuoso.about.operator_name' => '']);
        $this->assertStringContainsString('Where it is kept: On this server, until you delete it.', $terms->text(new FakeBankProvider));

        config(['finuoso.about.operator_name' => 'Example Co']);
        $text = $terms->text(new FakeBankProvider);
        $this->assertStringContainsString('Where it is kept: On this server, run by Example Co, until you delete it.', $text);
        $this->assertStringContainsString('On this server, run by Example Co, until you delete it or close your account.', $text);
    }

    /** The layered notice: a summary first, which names every part the full terms cover. */
    public function test_the_summary_covers_every_part_of_the_full_terms(): void
    {
        $terms = (new BankConsentTerms)->sections(new FakeBankProvider);

        $this->assertSame(
            ['What Finuoso gets', 'What it is for', 'Where it is kept', 'Who else handles it', 'How to stop'],
            array_column($terms['summary'], 'label'),
        );
        $this->assertCount(count($terms['sections']), $terms['summary']);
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
