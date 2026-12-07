<?php

namespace App\Support;

use App\Enums\LimitState;

/**
 * What App\Services\KeyRingAudit found about the stored encrypted values
 * (App\Support\EncryptedColumns): how many read under the current APP_KEY,
 * how many only under a key in APP_PREVIOUS_KEYS, and how many under none at
 * all. **Counts only**, never a row — the status-page rule.
 *
 * A key problem is a declared thing that stopped working, not a figure
 * approaching a ceiling, so like BackupHealth it is a banner rather than a
 * LimitWatch: an unreadable value is Critical (a credential or a two-factor
 * secret that no configured key can open is already lost to its owner), and a
 * rotation left half-done is Watch.
 */
final readonly class KeyHealth
{
    /**
     * @param  array<string, array{label: string, checked: int, current: int, previous: int, unreadable: int}>  $columns  keyed "table.column"
     */
    public function __construct(
        public array $columns,
        /** Whether a column was sampled (the status check) rather than read in full (the command). */
        public bool $sampled,
        public int $previousKeys,
        /** Entries in APP_PREVIOUS_KEYS that are not a usable key at all. */
        public int $malformedPreviousKeys,
        /**
         * PASSKEYS_USER_HANDLE_SECRET unset, so it falls back to APP_KEY: rotating
         * the key would then change every user handle and break every passkey,
         * which no re-encryption can repair (config/passkeys.php).
         */
        public bool $passkeyHandleFollowsAppKey,
        /**
         * PASSKEYS_USER_HANDLE_SECRET set but blank. `env()` reads an empty value
         * as '' rather than unset, so it does not fall back to APP_KEY: the user
         * handles are HMAC'd under an empty key — stable, but not opaque. Advice
         * only, because changing the value is itself what breaks passkeys
         * already registered under it.
         */
        public bool $passkeyHandleSecretBlank = false,
    ) {}

    public function total(string $kind): int
    {
        return array_sum(array_column($this->columns, $kind));
    }

    public function state(): LimitState
    {
        return match (true) {
            $this->total('unreadable') > 0 => LimitState::Critical,
            $this->total('previous') > 0, $this->malformedPreviousKeys > 0, $this->passkeyHandleFollowsAppKey, $this->passkeyHandleSecretBlank => LimitState::Watch,
            default => LimitState::Ok,
        };
    }

    public function needsAttention(): bool
    {
        return $this->state() !== LimitState::Ok;
    }

    public function headline(): ?string
    {
        return match (true) {
            $this->total('unreadable') > 0 => trans_choice(
                ':count stored secret cannot be decrypted with any configured key.|:count stored secrets cannot be decrypted with any configured key.',
                $this->total('unreadable'),
            ),
            $this->total('previous') > 0 => trans_choice(
                ':count stored secret is still encrypted under a previous key.|:count stored secrets are still encrypted under a previous key.',
                $this->total('previous'),
            ),
            $this->malformedPreviousKeys > 0 => 'APP_PREVIOUS_KEYS holds an entry that is not a valid key.',
            $this->passkeyHandleFollowsAppKey => 'Passkeys depend on APP_KEY.',
            $this->passkeyHandleSecretBlank => 'The passkey handle secret is blank.',
            default => null,
        };
    }

    /** What to do about it, in one or two sentences — the same advice on the page and in the console. */
    public function advice(): ?string
    {
        return match (true) {
            $this->total('unreadable') > 0 => 'APP_KEY has changed and the key they were written under is not in APP_PREVIOUS_KEYS. '
                .'Put the old key back there and redeploy; until then the bank connections affected cannot sync, and the people affected cannot pass two-factor sign-in.',
            $this->total('previous') > 0 => 'Run finuoso:rotate-key to re-encrypt them under the current key; until then the old key cannot be dropped from APP_PREVIOUS_KEYS.',
            $this->malformedPreviousKeys > 0 => 'It is ignored, so anything encrypted under the key it was meant to be cannot be read. Check the value, which is comma-separated and keeps its base64: prefix.',
            $this->passkeyHandleFollowsAppKey => 'PASSKEYS_USER_HANDLE_SECRET is unset, so it falls back to APP_KEY and rotating the key would break every registered passkey. Set it to the current APP_KEY value now, and escrow it.',
            $this->passkeyHandleSecretBlank => 'PASSKEYS_USER_HANDLE_SECRET is set but empty, so passkey user handles are derived under an empty key and are not opaque. '
                .'If nobody has registered a passkey yet, set it to a long random string (openssl rand -base64 32) and escrow it. If anybody has, leave it blank: changing it breaks every registered passkey.',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'columns' => $this->columns,
            'sampled' => $this->sampled,
            'previous_keys' => $this->previousKeys,
            'malformed_previous_keys' => $this->malformedPreviousKeys,
            'passkey_handle_follows_app_key' => $this->passkeyHandleFollowsAppKey,
            'passkey_handle_secret_blank' => $this->passkeyHandleSecretBlank,
            'state' => $this->state()->value,
        ];
    }
}
