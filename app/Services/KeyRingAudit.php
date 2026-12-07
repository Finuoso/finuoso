<?php

namespace App\Services;

use App\Support\EncryptedColumns;
use App\Support\KeyHealth;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Which key each stored secret is encrypted under, and — for
 * finuoso:rotate-key — moving the ones under an old key onto the current one.
 * The list of what is stored encrypted is App\Support\EncryptedColumns.
 *
 * Laravel already *reads* under APP_PREVIOUS_KEYS, which is why a rotation
 * done the documented way breaks nothing on the day; what it never does is
 * write a value back, so the old key stays load-bearing for good. This asks
 * each value of the current key alone, then of each previous key, and so can
 * tell three states apart that the framework's own decrypt() folds into two.
 *
 * Plaintext is handled as raw bytes (`serialize: false` both ways): a column
 * Fortify wrote serialized stays serialized, an `encrypted:array` cast's JSON
 * stays JSON, and nothing here needs to know which. Nothing decrypted leaves
 * this class, and nothing it reports is more than a count.
 */
class KeyRingAudit
{
    /**
     * @param  ?int  $sample  newest rows per column to read (the status check); null reads every row
     */
    public function inspect(?int $sample = null): KeyHealth
    {
        [$current, $previous, $malformed] = $this->encrypters();
        $columns = [];

        foreach (EncryptedColumns::ALL as $spec) {
            $counts = ['label' => $spec['label'], 'checked' => 0, 'current' => 0, 'previous' => 0, 'unreadable' => 0];
            foreach ($this->values($spec, $sample) as $payload) {
                $counts['checked']++;
                $counts[$this->classify($payload, $current, $previous)[0]]++;
            }
            $columns["{$spec['table']}.{$spec['column']}"] = $counts;
        }

        return new KeyHealth(
            $columns,
            sampled: $sample !== null,
            previousKeys: count($previous),
            malformedPreviousKeys: $malformed,
            passkeyHandleFollowsAppKey: (string) config('passkeys.user_handle_secret') === (string) config('app.key'),
            passkeyHandleSecretBlank: trim((string) config('passkeys.user_handle_secret')) === '' && (string) config('app.key') !== '',
        );
    }

    /**
     * Re-encrypt under the current key every value only a previous key can
     * read. A value no configured key can read is left exactly as it is: it is
     * not this command's to destroy, and the key it needs may yet be found.
     *
     * Each write is a compare-and-set on the payload it read, so a value
     * rewritten meanwhile (a 2FA re-enrollment, a reconnect — both already
     * under the current key) is skipped rather than overwritten with an older
     * plaintext.
     *
     * @return array<string, int> rotated count, keyed "table.column"
     */
    public function rotate(): array
    {
        [$current, $previous] = $this->encrypters();
        $rotated = [];

        foreach (EncryptedColumns::ALL as $spec) {
            $key = "{$spec['table']}.{$spec['column']}";
            $rotated[$key] = 0;

            DB::table($spec['table'])->whereNotNull($spec['column'])->select(['id', $spec['column']])
                ->chunkById(200, function ($rows) use ($spec, $current, $previous, $key, &$rotated) {
                    foreach ($rows as $row) {
                        $payload = (string) $row->{$spec['column']};
                        [$state, $plain] = $this->classify($payload, $current, $previous);
                        if ($state !== 'previous') {
                            continue;
                        }
                        $rotated[$key] += DB::table($spec['table'])
                            ->where('id', $row->id)
                            ->where($spec['column'], $payload)
                            ->update([$spec['column'] => $current->encrypt($plain, false)]);
                    }
                });
        }

        return $rotated;
    }

    /**
     * @param  list<Encrypter>  $previous
     * @return array{0: 'current'|'previous'|'unreadable', 1: ?string}
     */
    private function classify(string $payload, Encrypter $current, array $previous): array
    {
        foreach (['current' => [$current], 'previous' => $previous] as $state => $encrypters) {
            foreach ($encrypters as $encrypter) {
                try {
                    return [$state, $encrypter->decrypt($payload, false)];
                } catch (DecryptException) {
                    // Not this key; the next one, then unreadable.
                }
            }
        }

        return ['unreadable', null];
    }

    /** @return iterable<string> */
    private function values(array $spec, ?int $sample): iterable
    {
        $query = DB::table($spec['table'])->whereNotNull($spec['column']);
        if ($sample !== null) {
            return $query->orderByDesc('id')->limit($sample)->pluck($spec['column']);
        }

        return $query->select(['id', $spec['column']])->lazyById(200, 'id')->pluck($spec['column']);
    }

    /**
     * The current key on its own — *not* the application's encrypter, which
     * silently falls back to the previous keys and so cannot say which key
     * answered — and each previous key on its own.
     *
     * @return array{0: Encrypter, 1: list<Encrypter>, 2: int}
     */
    private function encrypters(): array
    {
        $cipher = (string) config('app.cipher');
        $current = new Encrypter($this->parse((string) config('app.key')), $cipher);
        $previous = [];
        $malformed = 0;

        foreach (array_filter((array) config('app.previous_keys', [])) as $key) {
            try {
                $previous[] = new Encrypter($this->parse(trim((string) $key)), $cipher);
            } catch (Throwable) {
                $malformed++;
            }
        }

        return [$current, $previous, $malformed];
    }

    /** The framework's own reading of a key value (EncryptionServiceProvider::parseKey). */
    private function parse(string $key): string
    {
        return str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7)) : $key;
    }
}
