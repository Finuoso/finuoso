<?php

namespace App\Guidance\Rules;

use App\BankSync\HeldReview;
use App\Enums\BankConnectionStatus;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\BankConnection;
use App\Models\User;

/**
 * Bank rows a sync held back as possible duplicates and nobody has answered.
 *
 * Holding is the safe failure — a doubled row is harder to notice than a
 * missing one — but it is still a failure until its owner decides: a held row
 * that was genuine is spending the ledger does not show. The sync runs with
 * nobody watching, so without this the only sign is a count on a card that
 * ships collapsed. See the held-review rule in docs/bank-sync-rules.md.
 *
 * Monthly: a queue cleared and refilled by a later sync is a new fact.
 */
class BankHeldReviewRule extends GuidanceRule
{
    public function key(): string
    {
        return 'bank-held-review';
    }

    public function label(): string
    {
        return 'Bank transactions to review';
    }

    public function description(): string
    {
        return 'Transactions from a bank feed that were held back as possible duplicates.';
    }

    public function priority(): int
    {
        return 35;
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

        $counts = app(HeldReview::class)->counts((int) $user->id);
        $total = array_sum($counts);
        if ($total === 0) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: $total === 1
                ? '1 bank transaction is waiting for you'
                : "{$total} bank transactions are waiting for you",
            body: ($total === 1 ? 'It looked' : 'They looked').' like something already in your ledger, so '
                .($total === 1 ? 'it was' : 'they were').' held back rather than written twice. '
                .'Until you say which are duplicates and which are not, any that were genuine are missing from your totals.',
            ctaLabel: 'Review',
            ctaUrl: route('bank-review.index'),
            severity: Severity::Info,
            context: ['held' => $total],
        );
    }
}
