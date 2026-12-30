<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Transaction;

/** Two ledger rows that look like one payment to a card, as the review draws them. */
final readonly class CardPaymentOffer
{
    public string $token;

    public function __construct(public Transaction $out, public Transaction $in)
    {
        $this->token = $out->id.'-'.$in->id;
    }

    /**
     * The category linking would take off the card's side. A transfer has one
     * category at most, so the paying side's is the one that stays.
     */
    public function cleared(): ?Category
    {
        return $this->in->category;
    }

    /**
     * Filed alike on both sides, the two cancel out today. Keeping only the
     * paying side's would turn a payment that counted as nothing into spending.
     */
    public function clearsBoth(): bool
    {
        return $this->in->category_id !== null && $this->in->category_id === $this->out->category_id;
    }

    /** The category the transfer is left with. */
    public function kept(): ?Category
    {
        return $this->clearsBoth() ? null : $this->out->category;
    }
}
