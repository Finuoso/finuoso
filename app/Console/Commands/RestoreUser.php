<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserDataRestorer;
use App\Support\UserDataRestoreRefused;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The restore from Settings → Your data, for an operator: a file over the
 * page's 10 MB, or an account moved between instances on someone's behalf.
 * Same restorer, same refusals; only the request's memory and time limits are
 * gone. See the restore rule in docs/user-accounts.md.
 */
class RestoreUser extends Command
{
    protected $signature = 'finuoso:restore-user
        {email : The account to restore into, which must be empty}
        {file : Path to the JSON export}
        {--dry-run : Show what would be restored, and write nothing}';

    protected $description = 'Restore an empty account from a Finuoso JSON export';

    public function handle(UserDataRestorer $restorer): int
    {
        $user = User::query()->where('email', Str::lower(trim((string) $this->argument('email'))))->first();

        if (! $user) {
            $this->error("No user with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        $path = (string) $this->argument('file');

        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        // A large ledger decodes to several times its size on disk.
        if ((int) ini_get('memory_limit') > 0 && (int) ini_get('memory_limit') < 1024) {
            ini_set('memory_limit', '1024M');
        }

        Auth::setUser($user);

        try {
            $file = $restorer->read((string) file_get_contents($path));
            $preview = $restorer->preview($user, $file);
        } catch (UserDataRestoreRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Records', 'Count'], collect($preview['restoring'])
            ->map(fn (int $count, string $section) => [ucfirst(UserDataRestorer::label($section)), $count])
            ->values()->all());

        foreach ($preview['skipped'] as $section => $skip) {
            $this->line("Not restored: {$section} ({$skip['count']}). {$skip['reason']}");
        }

        foreach ([...$preview['notes'], ...array_map(fn ($s) => "Not restored: {$s}, which this version does not have.", $preview['unknown'])] as $note) {
            $this->line($note);
        }

        if ($preview['blocked']) {
            $this->error($preview['blocked']);

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        try {
            $counts = $restorer->restore($user, $file);
        } catch (UserDataRestoreRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // The page's restore is the user acting on their own account; this is
        // somebody else writing a whole history into it, so it leaves a line.
        Log::channel('auth')->notice('Account restored from export by console', [
            'user_id' => $user->id,
            'email' => $user->email,
            'records' => array_sum($counts),
        ]);

        $this->info('Restored '.array_sum($counts).' '.Str::plural('record', array_sum($counts))." into {$user->email}.");

        return self::SUCCESS;
    }
}
