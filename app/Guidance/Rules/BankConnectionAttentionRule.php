<?php

namespace App\Guidance\Rules;

use App\Enums\BankConnectionStatus;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\BankConnection;
use App\Models\User;

/**
 * A bank connection that has stopped syncing until its owner acts — the Bridge
 * refused the credential, a subscription lapsed, the row ceiling was reached.
 *
 * In the app, this is the only way its owner hears about it (an email says so
 * too — the attention-mail rule). The sync runs in a worker
 * with nobody watching, records the failure on the connection, and stops
 * (failure is the connection's state — docs/bank-sync-rules.md); without a
 * nudge the ledger simply goes quiet and reads as a month with no spending.
 *
 * Monthly rather than once: a connection repaired and broken again is a new
 * fact, and one dismissed in March and still broken in May is worth a word.
 */
class BankConnectionAttentionRule extends GuidanceRule
{
    public function key(): string
    {
        return 'bank-connection-attention';
    }

    public function label(): string
    {
        return 'Bank connection needs attention';
    }

    public function description(): string
    {
        return 'A bank connection that has stopped syncing until you reconnect it.';
    }

    public function priority(): int
    {
        return 30;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function requiresAccounts(): bool
    {
        return true;
    }

    public function helpKey(): ?string
    {
        return 'bank-sync';
    }

    public function dormantReason(User $user): ?string
    {
        if (! config('finuoso.bank_sync.enabled')) {
            return 'once bank sync is available on this server';
        }

        return BankConnection::forUser()->where('status', '!=', BankConnectionStatus::Disconnected)->doesntExist()
            ? 'once you connect a bank'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        if (! config('finuoso.bank_sync.enabled')) {
            return null;
        }

        $stuck = BankConnection::forUser()
            ->where('status', BankConnectionStatus::NeedsAttention)
            ->orderBy('last_error_at')
            ->get(['id', 'label', 'last_error', 'last_error_at']);

        if ($stuck->isEmpty()) {
            return null;
        }

        $first = $stuck->first();
        $name = $first->label ?? 'A bank connection';

        return new Nudge(
            key: $this->key(),
            title: $stuck->count() === 1
                ? "{$name} has stopped syncing"
                : "{$stuck->count()} bank connections have stopped syncing",
            body: ($first->last_error_at ? 'Since '.$first->last_error_at->format('F j').', ' : '')
                .'no new transactions have arrived from '.($stuck->count() === 1 ? 'it' : 'them')
                .', so the ledger looks quieter than your spending really was. '
                .($first->last_error ? "The bank sync service said: \"{$first->last_error}\" " : '')
                .'Reconnecting keeps every ledger link and picks up where it stopped.',
            ctaLabel: 'Reconnect',
            ctaUrl: route('accounts.index').'#bankConnections',
            severity: Severity::Warning,
            context: ['connections' => $stuck->pluck('id')->all()],
        );
    }
}
