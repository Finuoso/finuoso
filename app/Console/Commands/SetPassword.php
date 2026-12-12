<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PasswordPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

class SetPassword extends Command
{
    protected $signature = 'finuoso:set-password {email : Email of the user}';

    protected $description = 'Set a user\'s password from the console (bootstrap path for the seeded owner)';

    public function handle(): int
    {
        $user = User::query()->where('email', Str::lower(trim((string) $this->argument('email'))))->first();

        if (! $user) {
            $this->error("No user with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        $min = PasswordPolicy::MIN_LENGTH;
        $password = $this->secret("New password (min {$min} characters)");

        if ($password !== $this->secret('Confirm password')) {
            $this->error('Passwords do not match.');

            return self::FAILURE;
        }

        if (strlen((string) $password) < $min) {
            $this->error("Password must be at least {$min} characters.");

            return self::FAILURE;
        }

        $user->forceFill(['password' => $password])->save();

        // The web paths all leave an auth.log line (LogAuthEvent's Password
        // reset); this one bypasses every one of them, so it leaves its own.
        Log::channel('auth')->notice('Password set from console', [
            'user_id' => $user->id,
            'email' => $user->email,
            'is_admin' => (bool) $user->is_admin,
        ]);

        $this->info("Password updated for {$user->email}.");

        return self::SUCCESS;
    }
}
