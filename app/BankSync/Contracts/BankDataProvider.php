<?php

namespace App\BankSync\Contracts;

use App\BankSync\ConnectFlow;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderRateLimited;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\FetchResult;
use App\BankSync\ProviderCapabilities;
use App\BankSync\ProviderGrant;
use Carbon\CarbonImmutable;

/**
 * One aggregator — SimpleFIN, and whatever replaces or joins it. The rest of
 * bank sync knows providers only through this contract, which is what makes a
 * pivot one new class plus a ProviderRegistry line rather than a rewrite. See
 * the provider contract rule in docs/bank-sync-rules.md.
 *
 * An adapter **translates and does nothing else**: it turns the provider's
 * shapes into the value objects below, normalizes amounts to Finuoso's
 * inflow-positive sign, and maps its errors onto the three exceptions. It never
 * touches the database, never truncates or sanitizes (BankSyncer does that once,
 * for every provider), and never decides what reaches the ledger.
 *
 * **Two kinds of secret, kept apart** (the per-user credential rule). A *user's*
 * credential is whatever claim() returned — stored encrypted on that user's
 * connection and handed back verbatim as `$secret`, its shape the adapter's
 * private business. An *application's* credential (an API key, a client
 * certificate) is the operator's, read by the adapter from configuration and
 * never stored on a row; isConfigured() reports whether it is there.
 */
interface BankDataProvider
{
    /** Stable identifier, stored on every connection — never rename one. */
    public function key(): string;

    public function label(): string;

    public function capabilities(): ProviderCapabilities;

    /**
     * Whether the operator has supplied everything the *application* needs —
     * true outright for a provider that needs nothing (SimpleFIN). A provider
     * that is enabled but not configured is not offered.
     */
    public function isConfigured(): bool;

    /**
     * How a user obtains the input claim() takes. `$repairing` is the stored
     * secret of a connection being reconnected — empty for a new one — so a
     * widget that repairs in place (an update mode keyed on the provider's
     * own enrollment or item id) can say which; it may surface an identifier, never a
     * credential, since the flow is rendered into a page.
     *
     * @param  array<string, mixed>  $repairing
     */
    public function connectFlow(array $repairing = []): ConnectFlow;

    /**
     * Prove a widget's answer is the provider's, against the nonce this server
     * issued for it (ConnectFlow::$nonceOption) — the browser carried it, so
     * without this anything posted to the connect endpoint would be claimed.
     * Asked only for a Widget flow arriving through the page; the console's
     * operator is trusted. A Paste flow has nothing to verify.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ProviderAuthFailed when the answer cannot be verified
     */
    public function verifyConnect(array $input, string $nonce): void;

    /**
     * What a Widget flow whose ConnectFlow::$session is set can only have at
     * the moment it opens — a per-user token the provider issues and lets
     * expire, such as a Plaid link token — merged over connectFlow()'s options.
     * Asked by the page when the widget is clicked, never while drawing it, so
     * a page view costs the provider nothing. `$userRef` is a stable id for the
     * user, never personal information. `$repairing` as for connectFlow().
     * Return [] for a provider with no such step.
     *
     * @param  array<string, mixed>  $repairing
     * @return array<string, mixed>
     *
     * @throws ProviderAuthFailed when the repairing credential is refused
     * @throws ProviderUnavailable
     */
    public function widgetSession(string $userRef, array $repairing = []): array;

    /**
     * Exchange what the user brought — a pasted setup token, or whatever a
     * provider widget handed back — for a long-lived credential. An array
     * because a widget's answer is a structure (typically a token, the
     * provider's id for the enrollment and an institution); connectFlow() says which keys.
     *
     * `$repairing` is the stored secret of a connection being reconnected,
     * empty for a new one. A widget that repairs in place may answer with it
     * unchanged, since its enrollment's credential did not change (Plaid's
     * update mode); a provider that issues a new one ignores it.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $repairing
     *
     * @throws ProviderAuthFailed when the credential is refused or malformed
     * @throws ProviderUnavailable
     */
    public function claim(array $input, array $repairing = []): ProviderGrant;

    /**
     * Accounts, their balances and their transactions in [$from, $to]. The
     * window never exceeds capabilities()->maxWindowDays — the caller chunks.
     *
     * @param  array<string, mixed>  $secret
     *
     * @throws ProviderAuthFailed when the credential no longer works
     * @throws ProviderRateLimited
     * @throws ProviderUnavailable
     */
    public function fetch(array $secret, CarbonImmutable $from, CarbonImmutable $to): FetchResult;

    /**
     * Whether the provider holds this connection's whole history yet. Asked
     * before a connection's first sync is recorded, and only then: a provider
     * that gathers history after the claim (Plaid sends the latest days first)
     * would otherwise have its later, older rows fall outside every window
     * the engine asks again. A provider that answers from the bank on every
     * request (SimpleFIN) says true without a request.
     *
     * @param  array<string, mixed>  $secret
     *
     * @throws ProviderAuthFailed
     * @throws ProviderRateLimited
     * @throws ProviderUnavailable
     */
    public function historyComplete(array $secret): bool;

    /**
     * Tell the provider to forget the credential. False when the provider
     * offers no way to (the user then revokes it at the provider themselves).
     *
     * @param  array<string, mixed>  $secret
     */
    public function revoke(array $secret): bool;
}
