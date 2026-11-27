<?php

namespace App\Support;

use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;

/**
 * One row the guided needs-analysis setup offers.
 *
 * Deliberately not an unsaved InsuranceLineItem. A starter row carries three
 * things a model has nowhere to put — whether it arrives ticked, where its
 * figure came from, and a prompt for the reader — and building it as a model
 * would invite somebody to save it directly, bypassing the normalization rules
 * in InsuranceLineItemInput.
 *
 * `amount` is nullable, and that is the whole shape of the honesty rule this
 * feature runs on: a row Finuoso can derive a figure for arrives with one, and a
 * row it cannot arrives blank with a prompt rather than with a plausible-looking
 * number nobody sourced. A blank row is simply not written — `base_amount` is
 * required — so an unanswered prompt costs nothing.
 */
final readonly class StarterLineItem
{
    public function __construct(
        public string $name,
        public InsuranceLineItemKind $kind,
        public ?float $amount = null,
        public ?InsuranceLineItemLink $link = null,
        public ?int $linkId = null,
        public float $growthPct = 0.0,
        /** Where the figure came from, shown beside it. Null for a row with no figure. */
        public ?string $source = null,
        /** What to think about, shown under a row the app could not fill in. */
        public ?string $prompt = null,
        /** Ticked on arrival. False for a row that is a suggestion rather than a fact. */
        public bool $checked = true,
    ) {}

    /** A linked row's figure is the link's business, so its box is a readout. */
    public function isLinked(): bool
    {
        return $this->link !== null;
    }
}
