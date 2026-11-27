<?php

namespace App\Console\Commands;

use App\Support\FirstRunSetup;
use Illuminate\Console\Command;

/**
 * Prints where and with what code to finish first-run setup. Run by the
 * `release` container after every migration, so `docker compose logs release`
 * is where a fresh install's owner finds it; on a claimed install it says so
 * and nothing more. See App\Support\FirstRunSetup.
 */
class SetupCode extends Command
{
    protected $signature = 'finuoso:setup-code';

    protected $description = 'Print the first-run setup address and code while no administrator exists';

    public function handle(): int
    {
        if (! FirstRunSetup::isOpen()) {
            $this->line('Setup is complete: this install has an administrator.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('No administrator yet. Finish setting up Finuoso at');
        $this->line('  '.route('setup.show'));
        $this->line('Setup code: '.FirstRunSetup::code());
        $this->newLine();

        return self::SUCCESS;
    }
}
