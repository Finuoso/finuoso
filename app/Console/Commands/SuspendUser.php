<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserSuspender;
use App\Support\AdminRoster;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The console half of /settings/users, and the escape hatch from it.
 *
 * Worth its own command for the same reason finuoso:set-password is: the moment
 * an operator most needs to close an account's doors may be the moment the admin
 * UI is the broken thing, or the moment the only administrator is the account in
 * question — which the page refuses and this does not, because a console caller
 * has already proved more than a session can.
 */
class SuspendUser extends Command
{
    protected $signature = 'finuoso:suspend {email : Email of the user}
                            {--reinstate : Lift a suspension instead of applying one}
                            {--force : Suspend even the last administrator}';

    protected $description = 'Suspend or reinstate an account, and sign it out everywhere';

    public function handle(UserSuspender $suspender): int
    {
        $user = User::query()->where('email', Str::lower(trim((string) $this->argument('email'))))->first();

        if (! $user) {
            $this->error("No user with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        // Console commands have no signed-in user. The actor recorded in the
        // auth log is the account itself, which is honest — "suspended from the
        // console" is what happened, and inventing an operator identity the
        // process does not have would be worse than naming none.
        if ($this->option('reinstate')) {
            $suspender->reinstate($user, $user);
            $this->info("{$user->email} can sign in again.");

            return self::SUCCESS;
        }

        if (! $this->option('force') && AdminRoster::isLastAdmin($user)) {
            $this->error('This is the only administrator account left, and Finuoso has no public '
                .'sign-up — suspending it would leave nobody able to invite anyone.');
            $this->line('Pass --force if you mean it.');

            return self::FAILURE;
        }

        // Always through the service, never a direct write: the transaction, the
        // session revocation, the remember-token cycle and the auth-log line all
        // belong together, and a second writer here would be a second chance to
        // forget one of them.
        $suspender->suspend($user, $user, force: true);

        $this->info("{$user->email} is suspended and signed out everywhere.");

        return self::SUCCESS;
    }
}
