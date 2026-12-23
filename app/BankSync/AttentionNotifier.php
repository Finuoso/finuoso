<?php

namespace App\BankSync;

use App\Enums\BankConnectionStatus;
use App\Enums\EmailList;
use App\Mail\BankConnectionAttentionMail;
use App\Models\BankConnection;
use App\Support\UserClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;

/**
 * Tells a connection's owner, by email, that its feed has stopped — the
 * attention-mail rule in docs/bank-sync-rules.md. Sync runs in a worker with
 * nobody watching and records a failure on the connection; the in-app nudge is
 * then the only word of it, which reaches nobody who has stopped signing in
 * because the numbers stopped moving.
 *
 * **Once per run of trouble.** A connection that needs its owner (a refused
 * credential, the row ceiling) mails at once. One that is still Active but
 * erroring — a lapsed subscription, a provider that is down, one bank inside
 * the Bridge wanting a sign-in — mails only after it has failed for
 * `attention_mail_after_days`, since most of those clear on their own. A clean
 * sync ends the run and re-arms it.
 *
 * Called from BankConnection's saved hook, so every writer of a connection's
 * state is covered without having to remember. Its own writes are quiet, so
 * it does not call itself. It takes the owner from the row and never from a
 * session (the owner-in-the-worker rule).
 */
final class AttentionNotifier
{
    public function observe(BankConnection $connection): void
    {
        // Read from the row, not the instance: the two columns are written
        // quietly here, so a model loaded before an earlier call still carries
        // their old values, and trusting it would mail twice or never re-arm.
        $state = BankConnection::query()->whereKey($connection->getKey())->toBase()->first(['failing_since', 'attention_mailed_at']);
        if ($state === null) {
            return;
        }

        if ($connection->status === BankConnectionStatus::Disconnected || $connection->last_error === null) {
            if ($state->failing_since !== null || $state->attention_mailed_at !== null) {
                $this->write($connection, null, null);
            }

            return;
        }

        $now = CarbonImmutable::now();
        $since = $state->failing_since === null ? $now : CarbonImmutable::parse($state->failing_since);
        $due = $connection->status === BankConnectionStatus::NeedsAttention
            || $since->lessThanOrEqualTo($now->subDays(max(0, (int) config('finuoso.bank_sync.attention_mail_after_days', 3))));

        $mail = $due && $state->attention_mailed_at === null;
        if ($state->failing_since === null || $mail) {
            $this->write($connection, $since, $mail ? $now : ($state->attention_mailed_at === null ? null : CarbonImmutable::parse($state->attention_mailed_at)));
        }
        if (! $mail) {
            return;
        }

        $user = $connection->user;
        if ($user === null || $user->isSuspended() || ! $user->settings->bank_emails || ! $user->settings->accounts_enabled) {
            return;
        }

        Mail::to($user->email)->queue(new BankConnectionAttentionMail(
            label: $connection->label ?? $connection->provider()->label(),
            reason: (string) $connection->last_error,
            since: UserClock::local($since, $user)->toFormattedDateString(),
            stopped: $connection->status === BankConnectionStatus::NeedsAttention,
            unsubscribeUrl: EmailList::Bank->unsubscribeUrl($user),
        ));
    }

    /** A query update, so it raises no saved event and cannot call back into observe(). */
    private function write(BankConnection $connection, ?CarbonImmutable $since, ?CarbonImmutable $mailed): void
    {
        BankConnection::query()->whereKey($connection->getKey())->toBase()->update([
            'failing_since' => $since,
            'attention_mailed_at' => $mailed,
        ]);
        $connection->setRawAttributes([
            ...$connection->getAttributes(),
            'failing_since' => $since?->toDateTimeString(),
            'attention_mailed_at' => $mailed?->toDateTimeString(),
        ], true);
    }
}
