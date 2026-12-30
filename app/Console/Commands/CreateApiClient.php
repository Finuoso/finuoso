<?php

namespace App\Console\Commands;

use App\Support\CspAllowances;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Laravel\Passport\ClientRepository;

/**
 * Registers an app that may sign users in through the client API — the mobile
 * app, today — and prints the client id it is built with.
 *
 * Always a **public** authorization-code client: PKCE, refresh tokens, and no
 * secret, since a secret compiled into an app on somebody's phone is a secret
 * everybody has. Passport's own `passport:client` asks a series of questions
 * whose wrong answers are a confidential client or a password grant; this asks
 * none. A third-party MCP connector will arrive by dynamic registration
 * instead, and never through here.
 *
 * Each redirect is held to the rule the consent screen widens its policy by
 * (CspAllowances::allowFormRedirects): an https URL or a private-use scheme,
 * never one that can run or embed content. Checked here as well so a bad one
 * is refused when it is typed rather than on the first sign-in.
 */
class CreateApiClient extends Command
{
    protected $signature = 'finuoso:api-client
                            {name : What the consent screen calls it, e.g. "Finuoso for iPhone"}
                            {--redirect=* : A redirect URI the app receives the code on (repeatable)}';

    protected $description = 'Register a public OAuth client (PKCE, no secret) for the client API';

    public function handle(ClientRepository $clients): int
    {
        $redirects = array_values(array_filter(array_map('trim', (array) $this->option('redirect'))));

        if ($redirects === []) {
            $this->error('Give at least one --redirect, e.g. --redirect=finuoso://auth');

            return self::FAILURE;
        }

        try {
            (new CspAllowances)->allowFormRedirects($redirects);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $client = $clients->createAuthorizationCodeGrantClient(
            (string) $this->argument('name'),
            $redirects,
            confidential: false,
        );

        $this->info("Client created: {$client->name}");
        $this->line("Client id: {$client->getKey()}");

        $this->line("To let the app find this id by itself, set FINUOSO_API_APP_CLIENT_ID={$client->getKey()} in .env.");

        if (! config('finuoso.api.enabled')) {
            $this->warn('The client API is off (FINUOSO_API_ENABLED); nothing can sign in until it is on.');
        }

        return self::SUCCESS;
    }
}
