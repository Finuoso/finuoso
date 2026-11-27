<?php

namespace App\Enactment;

/**
 * What sort of thing a follow-up asks the reader to go and do.
 *
 * The kind owns its own copy — the label on the badge and, more importantly,
 * *who the reader has to deal with* — for the reason App\Enums\FundingGap and
 * App\Support\TransferOfferVerdict both exist: copy written at the call site
 * drifts, and this copy is written in two places already (the follow-ups page
 * and the card on the Plans and Strategies tabs).
 *
 * `whoWith()` is deliberately a *counterparty*, never a channel. The app knows
 * no phone number, no portal and no branch, so "the card's issuer" is the most
 * it can honestly say; "call them" would be inventing a fact about the reader's
 * bank. It is derived rather than frozen onto the row for the same reason the
 * enum owns it at all — improving this sentence should improve it everywhere,
 * including on follow-ups written months ago. Everything that carries a *figure*
 * is frozen instead; see App\Models\EnactmentItem.
 */
enum EnactmentKind: string
{
    case OpenAccount = 'open_account';

    case MoveBalance = 'move_balance';

    case PayLumpSum = 'pay_lump_sum';

    case RequestRate = 'request_rate';

    case ChangePayment = 'change_payment';

    case ChangeContribution = 'change_contribution';

    case Rebalance = 'rebalance';

    /** Short badge text, in the app's voice rather than the enum's. */
    public function label(): string
    {
        return match ($this) {
            self::OpenAccount => 'Open an account',
            self::MoveBalance => 'Move a balance',
            self::PayLumpSum => 'Make a payment',
            self::RequestRate => 'Ask for a rate',
            self::ChangePayment => 'Change a payment',
            self::ChangeContribution => 'Change a contribution',
            self::Rebalance => 'Check how it is invested',
        };
    }

    /** Who the reader has to deal with. A counterparty, never a channel. */
    public function whoWith(): string
    {
        return match ($this) {
            self::OpenAccount => 'The card or lender you are opening it with',
            self::MoveBalance => 'The card you are moving it to',
            self::PayLumpSum => 'Whoever you pay the debt from',
            self::RequestRate => 'The debt’s issuer',
            self::ChangePayment => 'Wherever your payments are set up',
            self::ChangeContribution => 'Payroll, or whoever runs the account',
            self::Rebalance => 'Whoever runs the account',
        };
    }
}
