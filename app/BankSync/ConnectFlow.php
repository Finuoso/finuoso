<?php

namespace App\BankSync;

/**
 * How a provider is connected, stated by the adapter so whatever offers the
 * connection — the console today, the Accounts page later — renders it without
 * knowing which provider it is. See the connect-flow rule in
 * docs/bank-sync-rules.md.
 *
 * A widget brings third-party script into the page, so `cspSources` is the
 * provider's own declaration of what the Content-Security-Policy must allow on
 * the page that hosts it — and only that page (App\Support\CspAllowances).
 *
 * A widget's answer arrives through the browser, so it is only as good as the
 * provider's proof that it issued it: `nonceOption` names the setup option the
 * page puts a server-issued nonce into (App\BankSync\WidgetNonces), and the
 * adapter's verifyConnect() checks the provider's signature over it before
 * anything is claimed. Null for a widget with no such proof to offer.
 */
final readonly class ConnectFlow
{
    /**
     * @param  array<string, mixed>  $options  passed to the widget's setup call
     * @param  array<string, list<string>>  $cspSources  directive => sources, e.g. ['script-src' => ['https://cdn.example']]
     */
    public function __construct(
        public ConnectKind $kind,
        /** What the user is asked for, in their words. */
        public string $label,
        /** Where the user goes to get it, or to learn what it is. */
        public ?string $help = null,
        public ?string $script = null,
        public array $options = [],
        public array $cspSources = [],
        public ?string $nonceOption = null,
        /** The claim() input key a console prompt fills, so the console stays provider-blind. */
        public string $consoleField = 'setup_token',
        public string $consolePrompt = 'Setup token',
        /**
         * What to do before there is anything to paste, in order and in the
         * user's words — the provider is a separate service most people have
         * never heard of, and a bare "Setup token" box assumes they have. The
         * modal and the console both print these, from this one list.
         *
         * @var list<string>
         */
        public array $steps = [],
        /** The same, for repairing a connection that already exists. @var list<string> */
        public array $repairSteps = [],
        /** What the link to `help` is called, when "Get one here." is not enough. */
        public ?string $helpLabel = null,
        /**
         * What a pasted token looks like, so the modal can say "that is not
         * all of it" before a token that works once is sent: `base64-url` (a
         * base64 https address, SimpleFIN's) or null for no opinion. Only ever
         * a hint in the browser; claim() decides.
         */
        public ?string $tokenShape = null,
        /**
         * The provider's own privacy policy for the people whose bank data it
         * handles, linked from the consent the card asks for before connecting
         * (App\BankSync\BankConsentTerms). Null words the consent without a
         * link; set it only to an address read off the provider's own site.
         */
        public ?string $privacyPolicy = null,
        /**
         * A Widget whose options are finished only when it opens: the page
         * asks BankDataProvider::widgetSession() at the click and merges the
         * answer over `options`. For a provider whose setup needs a short-lived
         * per-user token (Plaid's link token), which drawing every page view
         * would spend for nothing, and which would expire on a page left open.
         */
        public bool $session = false,
    ) {}

    /**
     * @param  list<string>  $steps
     * @param  list<string>  $repairSteps
     */
    public static function paste(
        string $label,
        ?string $help = null,
        string $field = 'setup_token',
        array $steps = [],
        array $repairSteps = [],
        ?string $helpLabel = null,
        ?string $tokenShape = null,
        ?string $privacyPolicy = null,
    ): self {
        return new self(
            ConnectKind::Paste, $label, $help,
            consoleField: $field, consolePrompt: $label,
            steps: $steps, repairSteps: $repairSteps, helpLabel: $helpLabel, tokenShape: $tokenShape,
            privacyPolicy: $privacyPolicy,
        );
    }
}
