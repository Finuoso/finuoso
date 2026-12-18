<?php

namespace App\Console\Commands;

use App\BankSync\BankConnector;
use App\BankSync\BankConsentTerms;
use App\BankSync\ConnectFlow;
use App\BankSync\Contracts\BankDataProvider;
use App\BankSync\Exceptions\ConnectionRefused;
use App\BankSync\Exceptions\ProviderException;
use App\BankSync\ProviderRegistry;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Make, repair or re-link a bank connection from the console — the operator's
 * and the developer's way in until the Accounts page has one. Everything it
 * does is BankConnector's; this only asks the questions, and asks them as the
 * provider's connectFlow() words them, so a new provider needs nothing here.
 *
 * Claiming spends a setup token, so it is asked for as a secret and never
 * echoed. A widget provider has no token to paste in real use; for a sandbox
 * run, paste what its widget returned.
 *
 * A connect, and a repair the card would ask about, first shows the same terms
 * the card does and asks the operator to affirm the owner agreed to them, then
 * records that as the card does, marked as from the console. Re-linking claims
 * nothing, so it asks nothing. The consent rule in docs/bank-sync-rules.md.
 */
class BankConnect extends Command
{
    protected $signature = 'finuoso:bank-connect {email : Email of the user who owns the connection}
                            {--reconnect= : Give an existing connection new credentials, keeping its links}
                            {--connection= : Re-link an existing connection\'s accounts, without claiming}';

    protected $description = 'Connect a user to a bank sync provider and link its accounts to their ledgers';

    public function handle(BankConnector $connector, ProviderRegistry $registry, BankConsentTerms $terms): int
    {
        $user = User::query()->where('email', Str::lower(trim((string) $this->argument('email'))))->first();
        if (! $user) {
            $this->error("No user with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        try {
            if ($id = $this->option('reconnect')) {
                $connection = $this->owned($user, $id);
                // Asked again only when the card would ask (neededFor()).
                if ($terms->neededFor($connection)) {
                    if (! $this->agreed($terms, $connection->provider(), $user, 'repaired')) {
                        return self::FAILURE;
                    }
                    $terms->recordFromConsole($user, $connection->provider(), $connection);
                }
                $connector->reconnect($connection, $this->ask_($connection->provider()->connectFlow()));
                $this->info("Connection #{$connection->id} is active again.");
            } elseif ($id = $this->option('connection')) {
                $connection = $this->owned($user, $id);
            } else {
                $provider = $registry->offered($user);
                if ($provider === null) {
                    $this->error('No provider is offered. Set BANK_SYNC_ENABLED=true, BANK_SYNC_PROVIDER, that provider\'s own switch, and any credentials it needs.');

                    return self::FAILURE;
                }
                if (! $this->agreed($terms, $provider, $user, 'connected')) {
                    return self::FAILURE;
                }
                $input = $this->ask_($provider->connectFlow());
                // Recorded before the provider is asked, as the card records it,
                // so it stays on record even if the claim then fails.
                $consent = $terms->recordFromConsole($user, $provider);
                $connection = $connector->connect($user, $provider->key(), $input);
                $consent->forceFill(['bank_connection_id' => $connection->id])->save();
                $this->info("Connected to {$provider->label()} (connection #{$connection->id}).");
            }

            try {
                foreach ($connector->discover($connection) as $warning) {
                    $this->warn($warning);
                }
            } catch (ProviderException|ValidationException $e) {
                // The connection is saved, so say so and leave the failure on it
                // for the Accounts page rather than reporting a refusal.
                $connector->noteFailure($connection, $e);
                $this->error("Connection #{$connection->id} is saved, but its accounts could not be listed: {$connection->last_error}");
                $this->line("Sort that out, then: php artisan finuoso:bank-sync --connection={$connection->id} --now");

                return self::FAILURE;
            }
            $this->link($connector, $connection, $user);
        } catch (ProviderException|ConnectionRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first() ?? 'Refused.');

            return self::FAILURE;
        }

        $this->info("Done. Sync it with: php artisan finuoso:bank-sync --connection={$connection->id} --now");

        return self::SUCCESS;
    }

    /**
     * Show the terms the card shows and ask whether the owner agreed to them.
     * No by default, and so under --no-interaction: an unattended run cannot
     * vouch for anyone.
     */
    private function agreed(BankConsentTerms $terms, BankDataProvider $provider, User $user, string $verb): bool
    {
        $this->newLine();
        foreach (explode("\n", $terms->text($provider)) as $line) {
            $this->line($line);
        }
        $this->newLine();

        if ($this->confirm("Has {$user->email} read these terms and agreed to them?", false)) {
            return true;
        }
        $this->error("Nothing was {$verb}: the owner has to agree to how Finuoso uses their bank data first.");

        return false;
    }

    private function owned(User $user, string $id): BankConnection
    {
        return BankConnection::query()->where('user_id', $user->id)->findOrFail($id);
    }

    /** @return array<string, string> */
    private function ask_(ConnectFlow $flow): array
    {
        foreach ($flow->steps as $n => $step) {
            $this->line(($n + 1).'. '.$step);
        }
        if ($flow->help !== null) {
            $this->line("Get it from: {$flow->help}");
        }

        return [$flow->consoleField => (string) $this->secret($flow->consolePrompt)];
    }

    private function link(BankConnector $connector, BankConnection $connection, User $user): void
    {
        $ledgers = Account::query()->where('user_id', $user->id)->where('active', true)->orderBy('name')->get()->keyBy('name');
        $skip = "Don't link";

        foreach ($connection->remoteAccounts()->with('account')->get() as $remote) {
            // Ledgers another feed keeps are not offered; one held by a dead
            // connection, or by a draining one, is, since linking it here is
            // how it moves over.
            $kept = RemoteAccount::query()
                ->where('user_id', $user->id)
                ->whereNotNull('account_id')
                ->whereKeyNot($remote->id)
                ->with('connection')
                ->get()
                ->filter(fn (RemoteAccount $holder) => $connector->keeps($holder, $remote))
                ->pluck('account_id')
                ->all();
            $offered = $ledgers->reject(fn (Account $ledger) => in_array($ledger->id, $kept, true));

            $picked = $this->choice(
                "Link \"{$remote->name}\"".($remote->institution ? " ({$remote->institution})" : '').' to which ledger?',
                [$skip, ...$offered->keys()->all()],
                $remote->account?->name ?? $skip,
            );
            if ($picked === $skip) {
                $connector->link($remote, null);

                continue;
            }

            // Defaults to the handover date when a feed has written into this
            // ledger before, so moving it loses no days.
            $from = $this->ask('Write transactions posted on or after (YYYY-MM-DD)', $connector->suggestedSyncFrom($remote, $ledgers[$picked])->format('Y-m-d'));
            try {
                $connector->link($remote, $ledgers[$picked], CarbonImmutable::parse($from));
            } catch (ConnectionRefused $e) {
                $this->warn($e->getMessage());
            }
        }
    }
}
