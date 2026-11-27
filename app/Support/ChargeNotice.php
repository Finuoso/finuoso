<?php

namespace App\Support;

use Illuminate\Support\Number;

/**
 * What the app says about a card that is still being charged while it is being
 * paid down.
 *
 * Copy lives here rather than at the call sites for the reason
 * PayoffConstraintNotice and TransferOfferVerdict do: the same facts are read
 * by the edit-debt modal, the Debts tab and two guidance rules, and a second
 * phrasing of one answer is how two surfaces begin disagreeing. It is
 * **advisory only** — nothing here blocks a save or refuses a figure, in the
 * account-number-hint footing every debt-side notice keeps.
 *
 * `level` maps to a Bootstrap contextual suffix so a caller renders
 * `alert-{level}` without deciding severity for itself. Three of them, and the
 * distinction is real: `info` describes, `warning` says something in the plan
 * does not add up, `secondary` says nothing is wrong and here is the reading.
 */
final readonly class ChargeNotice
{
    public function __construct(
        public string $level,
        public string $text,
        public ?string $caveat = null,
    ) {}

    /**
     * What to say about a fresh reading of a card's ledger, before any figure
     * has been committed from it.
     *
     * Null when there is simply nothing to say — a card with no meaningful
     * charging needs no notice, and the modal renders its ordinary controls.
     */
    public static function forObservation(?ChargeObservation $observation): ?self
    {
        if ($observation === null) {
            return new self(
                'secondary',
                'No transactions on this account yet in the months we look at, so there is nothing to '
                    .'forecast from. Your payoff dates assume nothing new gets charged.',
            );
        }

        if (! $observation->isMeaningful()) {
            return new self(
                'secondary',
                'Barely anything has been charged to this card lately, so there is nothing worth adding '
                    .'to your plan.',
            );
        }

        // The finding that decides whether a forecast is offered at all. Shown
        // with its evidence rather than applied silently: the reader is the one
        // who knows whether they intend to keep clearing this card.
        if ($observation->isTransactor()) {
            return new self(
                'warning',
                'You are using this card rather than paying it down — '
                    .self::money($observation->grossCharges).' charged over these months while the balance went '
                    .'from '.self::money($observation->openingOwed).' to '
                    .self::money($observation->closingOwed).'. Forecasting charges on a card like this '
                    .'only ever reports that it never pays off, so no figure is offered.',
                'If you are about to stop using it, set the figure yourself — a frozen card charges nothing.',
            );
        }

        // A reduction can be negative — a card charged faster than it is paid —
        // and that is the sharper case rather than an edge one. Printing it
        // unsigned produced "a balance that came down -$2,400"; the direction
        // is chosen in words instead.
        $reduction = $observation->reduction();
        $movement = $reduction >= 0
            ? 'against a balance that came down '.self::money($reduction)
            : 'while the balance went up '.self::money(abs($reduction));

        return new self(
            'info',
            'This card has taken on '.self::money($observation->median()).'/mo in new charges lately, '
                .$movement.' over the same months.',
            self::interestCaveat(),
        );
    }

    /**
     * What to say about a figure already stored on a debt, given a fresh
     * reading of the same card.
     *
     * Null when the stored figure still describes the ledger — the ordinary
     * case, and the one that should be quiet.
     */
    public static function forStored(float $stored, ?ChargeObservation $observation): ?self
    {
        if ($observation === null || ! $observation->hasDriftedFrom($stored)) {
            return null;
        }

        $observed = $observation->median();

        // Both directions, and they are genuinely different messages. Someone
        // who cut their spending has earned the smaller number as much as
        // someone who did not has earned the warning, and telling the first
        // group off would be the feature's own failure mode.
        return $observed > $stored
            ? new self(
                'warning',
                'Your plan assumes '.self::money($stored).'/mo of new charges on this card, but it has '
                    .'been seeing '.self::money($observed).'/mo. Your payoff date is further out than it '
                    .'looks.',
            )
            : new self(
                'info',
                'You have been charging less than your plan assumes — '.self::money($observed)
                    .'/mo against the '.self::money($stored).'/mo it is built on. Updating it will bring '
                    .'your payoff date in.',
            );
    }

    /**
     * The one thing a reader cannot otherwise discover about the number.
     *
     * A card's own interest charge, if the issuer posts it as a transaction,
     * is inside the observed figure — and the engine also computes interest
     * from the APR, so the two count it twice. There is no signal that
     * separates that transaction from any other outflow, so this is disclosure
     * rather than machinery; the category breakdown beside it is what makes the
     * line findable.
     */
    public static function interestCaveat(): string
    {
        return 'This counts everything posted to the card. If your interest charges show up as '
            .'transactions, they are already counted through the card\'s APR — turn the figure down '
            .'to leave them out.';
    }

    /** @return array{level: string, text: string, caveat: string|null} */
    public function toArray(): array
    {
        return ['level' => $this->level, 'text' => $this->text, 'caveat' => $this->caveat];
    }

    private static function money(float $amount): string
    {
        return Number::currency($amount);
    }
}
