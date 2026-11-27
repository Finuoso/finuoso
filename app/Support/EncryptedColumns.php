<?php

namespace App\Support;

/**
 * Every stored value encrypted with APP_KEY — the one list finuoso:rotate-key
 * re-encrypts and the status page's key check samples, so the two cannot
 * disagree about what a key rotation has to carry.
 *
 * Three columns as of 0.3.0: a bank connection's credential (an
 * `encrypted:array` cast) and Fortify's two-factor secret and recovery codes
 * (`encrypt()`, serialized). Both shapes re-encrypt the same way — the
 * plaintext is taken as raw bytes and put back as raw bytes, serialized or not
 * — so a column here needs no note of how it was written.
 *
 * **Adding a column is one line here**, and forgetting it fails silently: the
 * day the old key is dropped from APP_PREVIOUS_KEYS, every value in it becomes
 * unreadable. Before adding an `encrypted` cast or an `encrypt()` call anywhere,
 * add its column. Not here, deliberately: the session and remember-me cookies
 * (transient, re-issued under the current key on every response), signed URLs
 * (an HMAC, nothing stored) and the passkey user handle, whose secret is its
 * own env value — see KeyHealth::$passkeyHandleFollowsAppKey.
 */
final class EncryptedColumns
{
    /** @var list<array{table: string, column: string, label: string}> */
    public const ALL = [
        ['table' => 'bank_connections', 'column' => 'credentials', 'label' => 'Bank connection credentials'],
        ['table' => 'users', 'column' => 'two_factor_secret', 'label' => 'Two-factor secrets'],
        ['table' => 'users', 'column' => 'two_factor_recovery_codes', 'label' => 'Two-factor recovery codes'],
    ];
}
