<?php

namespace App\Console\Commands;

use App\Services\KeyRingAudit;
use App\Support\KeyHealth;
use Illuminate\Console\Command;

/**
 * The second half of an APP_KEY rotation, which nothing did before: re-encrypt
 * every stored secret (App\Support\EncryptedColumns) that only a key in
 * APP_PREVIOUS_KEYS can still read, so the old key can finally be dropped.
 *
 * The first half stays the operator's, because it is an edit to the host's
 * .env and this runs inside a container: move the current APP_KEY into
 * APP_PREVIOUS_KEYS, set a new one (`php artisan key:generate --show` prints
 * one without writing anything), redeploy, then run this. The procedure, and
 * why each step is in that order, is the hosting operator's hardening checklist key rotation item.
 *
 * **It refuses while anything is unreadable** — a value no configured key can
 * open means the key it was written under is missing from APP_PREVIOUS_KEYS,
 * and rotating the rest would only tempt the operator to drop the list and
 * make that loss permanent. `--force` rotates what can be read and leaves the
 * rest untouched. Counts only, never a row, like the status page.
 */
class RotateKey extends Command
{
    protected $signature = 'finuoso:rotate-key
                            {--dry-run : Report what would be re-encrypted, and change nothing}
                            {--force : Rotate what can be read even while some values decrypt under no configured key}';

    protected $description = 'Re-encrypt stored secrets under the current APP_KEY, so a previous key can be retired';

    public function handle(KeyRingAudit $audit): int
    {
        $before = $audit->inspect();
        $this->report($before);

        $unreadable = $before->total('unreadable');
        $waiting = $before->total('previous');

        if ($before->malformedPreviousKeys > 0) {
            $this->warn(trans_choice(':count entry in APP_PREVIOUS_KEYS is not a valid key and was ignored.|:count entries in APP_PREVIOUS_KEYS are not valid keys and were ignored.', $before->malformedPreviousKeys));
        }

        if ($unreadable > 0 && ! $this->option('force')) {
            $this->error(trans_choice(
                ':count value decrypts under no configured key.|:count values decrypt under no configured key.', $unreadable,
            ));
            $this->line('Put the key it was written under back into APP_PREVIOUS_KEYS and redeploy, then run this again.');
            $this->line('Pass --force to re-encrypt everything else and leave those values as they are.');

            return self::FAILURE;
        }

        if ($waiting === 0) {
            $this->info('Nothing is encrypted under a previous key.');
            $this->retirementAdvice($before);

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info(trans_choice(':count value would be re-encrypted under the current key.|:count values would be re-encrypted under the current key.', $waiting));

            return self::SUCCESS;
        }

        $rotated = array_sum($audit->rotate());
        $after = $audit->inspect();

        $this->info(trans_choice('Re-encrypted :count value under the current key.|Re-encrypted :count values under the current key.', $rotated));
        if ($after->total('previous') > 0) {
            // Written meanwhile and re-read under an old key only if something
            // is still writing with one — a container that has not been
            // recreated since APP_KEY changed.
            $this->warn(trans_choice(':count value is still under a previous key; check that every container was recreated after the key changed, then run this again.|:count values are still under a previous key; check that every container was recreated after the key changed, then run this again.', $after->total('previous')));

            return self::FAILURE;
        }
        $this->retirementAdvice($after);

        return self::SUCCESS;
    }

    private function report(KeyHealth $health): void
    {
        $this->table(
            ['Stored secret', 'Current key', 'Previous key', 'No key'],
            array_map(fn (array $c) => [$c['label'], $c['current'], $c['previous'], $c['unreadable']], array_values($health->columns)),
        );
    }

    private function retirementAdvice(KeyHealth $health): void
    {
        if ($health->total('unreadable') === 0 && $health->previousKeys > 0) {
            $this->line('Every stored secret reads under the current key, so APP_PREVIOUS_KEYS can be emptied. '
                .'Doing so also ends any remember-me sign-in made before the key changed; those people sign in once more.');
        }

        if ($health->passkeyHandleFollowsAppKey) {
            $this->warn('PASSKEYS_USER_HANDLE_SECRET is unset and falls back to APP_KEY. Set it to the value passkeys were registered under '
                .'(the APP_KEY of that time) before retiring that key, or every registered passkey stops working.');
        }
    }
}
