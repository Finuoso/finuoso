<?php

namespace App\BankSync;

use App\BankSync\Contracts\BankDataProvider;
use App\Models\BankConnection;
use App\Models\BankConsent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What a user agrees to before a bank is connected or repaired, and the record
 * that they did. Plaid's End User Data addendum (Schedule 1 §1(a)) asks for
 * consent that names the data, its use and storage, who else handles it and
 * how to revoke it, is expressly accepted, and is recorded; this states it
 * once, for every provider, so the screen and the record cannot drift apart.
 *
 * The wording is one structure (sections()) that the card renders and that
 * text() flattens for the hash, so the hash is of what was shown. Changing any
 * word changes the hash; bump VERSION when that happens, so every connection
 * is asked again at its next Reconnect. BankConsentTermsTest pins the hash to
 * make that bump unforgettable. The consent rule in docs/bank-sync-rules.md.
 */
final class BankConsentTerms
{
    public const VERSION = 2;

    /**
     * @return array{
     *     title: string,
     *     intro: string,
     *     sections: list<array{heading: string, text?: string, items?: list<array{name: string, text: string, url?: ?string}>}>,
     *     policy: string,
     *     acceptance: string,
     * }
     */
    public function sections(BankDataProvider $provider): array
    {
        $name = $provider->label();
        $revoke = $provider->capabilities()->revocable
            ? ", and asks {$name} to end the connection"
            : ". {$name} cannot be told to end it from here, so end it there as well";

        return [
            'title' => "Connect your bank with {$name}",
            'intro' => "Finuoso uses {$name} to read your bank data. Your bank login goes to {$name}, never to Finuoso.",
            'sections' => [
                [
                    'heading' => 'What Finuoso receives',
                    'text' => "For each account you choose at {$name}: its name, its bank's name, its currency and balance, "
                        .'and its transactions (dates, amount, payee and description, and whether each is still pending). '
                        .'Finuoso never receives your bank password, and does not ask for or keep your full account numbers. '
                        ."An account's name from your bank may include its last few digits.",
                ],
                [
                    'heading' => 'What Finuoso does with it',
                    'text' => 'Shows your balances and transactions in your ledgers, and uses them in your budget, reports and '
                        .'suggestions inside Finuoso. Nothing else. Finuoso never sells your data and does not use it for advertising.',
                ],
                [
                    'heading' => 'Where it is kept',
                    'text' => 'On this server, until you delete it or close your account. '
                        .'Encrypted backups of the server keep a copy for a while after that, until they age out.',
                ],
                [
                    'heading' => 'Who else handles it',
                    'items' => [
                        [
                            'name' => $name,
                            'text' => 'collects the data from your bank and handles it under its own privacy policy.',
                            'url' => $provider->connectFlow()->privacyPolicy,
                        ],
                        [
                            'name' => 'The companies that run this server',
                            'text' => 'such as its hosting and email providers, which only run the service, and its backup store, which holds only encrypted copies.',
                        ],
                        [
                            'name' => 'An AI assistant',
                            'text' => 'only if you connect one to Finuoso yourself. It can then read the transactions you allow it to see.',
                        ],
                    ],
                ],
                [
                    'heading' => 'How to stop',
                    'text' => "Press Disconnect on the Bank connections card at any time. Finuoso stops reading your bank and deletes its access{$revoke}. "
                        .'Transactions already in your ledgers stay until you delete them or close your account.',
                ],
            ],
            'policy' => "More detail is in this server's privacy policy.",
            'acceptance' => 'By agreeing, you allow Finuoso to receive and use your bank data as described above.',
        ];
    }

    /** The shown wording as one string, the input to the hash. */
    public function text(BankDataProvider $provider): string
    {
        $terms = $this->sections($provider);
        $lines = [$terms['title'], $terms['intro']];
        foreach ($terms['sections'] as $section) {
            $lines[] = $section['heading'];
            if (isset($section['text'])) {
                $lines[] = $section['text'];
            }
            foreach ($section['items'] ?? [] as $item) {
                $lines[] = trim("{$item['name']}, {$item['text']} ".($item['url'] ?? ''));
            }
        }
        $lines[] = $terms['policy'];
        $lines[] = $terms['acceptance'];

        return implode("\n", $lines);
    }

    public function hash(BankDataProvider $provider): string
    {
        return hash('sha256', $this->text($provider));
    }

    /**
     * Whether Reconnect must ask again: no agreement to today's wording is on
     * record for this connection. A connection made before consent was asked
     * for has none, so its first Reconnect asks.
     */
    public function neededFor(BankConnection $connection): bool
    {
        return ! BankConsent::query()
            ->where('bank_connection_id', $connection->id)
            ->where('provider', $connection->provider)
            ->where('version', self::VERSION)
            ->exists();
    }

    /**
     * Refuse a post that did not agree to today's wording. The form posts the
     * version it showed, so a page drawn before the wording changed is refused
     * rather than recorded as agreeing to words it never showed.
     */
    public function ensureAccepted(Request $request, string $field): void
    {
        $posted = $request->input('consent');
        if ($posted === null || $posted === '' || $posted === false) {
            throw ValidationException::withMessages([$field => 'Read how Finuoso uses your bank data and agree to it before connecting.']);
        }
        if ((string) $posted !== (string) self::VERSION) {
            throw ValidationException::withMessages([$field => 'How Finuoso uses bank data was reworded since this page loaded. Reload the page, read it again and agree.']);
        }
    }

    /** Write the record, before the provider is asked for anything. */
    public function record(User $user, BankDataProvider $provider, Request $request, ?BankConnection $connection = null): BankConsent
    {
        return $this->write($user, $provider, $connection, 'web',
            $request->ip(), Str::limit((string) $request->userAgent(), 252, '...') ?: null);
    }

    /**
     * The same record from finuoso:bank-connect, once its operator has shown
     * the user's terms and affirmed that the user agreed to them. There is no
     * browser and no address of the user's to keep, so `source` is what says
     * the agreement was vouched for at the console rather than given on the card.
     */
    public function recordFromConsole(User $user, BankDataProvider $provider, ?BankConnection $connection = null): BankConsent
    {
        return $this->write($user, $provider, $connection, 'console', null, null);
    }

    private function write(User $user, BankDataProvider $provider, ?BankConnection $connection, string $source, ?string $ip, ?string $agent): BankConsent
    {
        return BankConsent::query()->forceCreate([
            'user_id' => $user->id,
            'bank_connection_id' => $connection?->id,
            'provider' => $provider->key(),
            'version' => self::VERSION,
            'text_hash' => $this->hash($provider),
            'source' => $source,
            'ip_address' => $ip,
            'user_agent' => $agent,
            'accepted_at' => now(),
        ]);
    }
}
