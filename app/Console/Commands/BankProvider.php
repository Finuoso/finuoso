<?php

namespace App\Console\Commands;

use App\BankSync\ProviderAssignment;
use App\BankSync\ProviderRegistry;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Which bank sync provider a user's new connections go through, when it is not
 * the instance's: the offered-and-served rule in docs/bank-sync-rules.md.
 *
 * Two uses. Before changing BANK_SYNC_PROVIDER, `--keep-live` keeps on the
 * outgoing provider everyone with a live connection there, so only they stay
 * and everyone else gets the new one. Afterwards, naming one user puts them
 * on a provider by hand, such as back on the old one when the new one cannot
 * reach their bank; there is no way for a user to do that themselves.
 */
class BankProvider extends Command
{
    protected $signature = 'finuoso:bank-provider
                            {provider : A provider key, or "default" to return a user to the instance\'s}
                            {email? : The one user to assign}
                            {--keep-live : Instead of one user, keep every user with a live connection on the provider}
                            {--dry-run : With --keep-live, count them and change nothing}';

    protected $description = 'Assign a user a bank sync provider, or keep a retiring provider\'s live users on it';

    public function handle(ProviderAssignment $assignment, ProviderRegistry $registry): int
    {
        $key = (string) $this->argument('provider');
        $email = $this->argument('email');

        if ($this->option('keep-live') === ($email !== null)) {
            $this->error('Name one user, or pass --keep-live, but not both.');

            return self::FAILURE;
        }

        try {
            if ($this->option('keep-live')) {
                if ($key === 'default') {
                    $this->error('--keep-live needs a provider key, not "default".');

                    return self::FAILURE;
                }
                $dry = (bool) $this->option('dry-run');
                $kept = $assignment->keepLive($key, $dry);
                $this->info(($dry ? 'Would keep' : 'Kept')." {$kept} ".Str::plural('user', $kept)." on {$registry->get($key)->label()}.");

                return self::SUCCESS;
            }

            $user = User::query()->where('email', Str::lower(trim((string) $email)))->first();
            if (! $user) {
                $this->error("No user with email {$email}.");

                return self::FAILURE;
            }

            $assignment->assign($user, $key === 'default' ? null : $key);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Said as what they will now see, which an assignment's fallback can make
        // differ from what was written.
        $offered = $registry->offered($user);
        $this->info($offered === null
            ? "{$user->email} is assigned, but no provider is offered to them: bank sync is off or the default is not served."
            : "New connections for {$user->email} now go through {$offered->label()}.");

        return self::SUCCESS;
    }
}
