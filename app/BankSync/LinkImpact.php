<?php

namespace App\BankSync;

/**
 * What saving a change to a feed would do, in the terms the confirm dialog
 * speaks. Pure data: BankConnector::previewLink() builds it, the controller
 * serves it as JSON, bank-link.js words it. See the feed-change rule in
 * docs/bank-sync-rules.md.
 */
final readonly class LinkImpact
{
    public function __construct(
        public bool $needsConfirm,
        public bool $unlinking,
        public bool $changesLedger,
        public bool $creating,
        /** The linked ledger, or for an unlinked feed the one it last wrote into. */
        public ?string $fromLedger,
        public ?string $toLedger,
        public MovePlan $move,
        public ?string $takeOverFrom,
        public int $stagedToWrite,
        public ?string $currentFrom,
        public ?string $newFrom,
        public bool $dateChanged,
        public bool $currentlyLinked = true,
        /** Written rows whose ledger transaction is gone, offered a reset when unlinking. */
        public int $resettable = 0,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'needs_confirm' => $this->needsConfirm,
            'unlinking' => $this->unlinking,
            'changes_ledger' => $this->changesLedger,
            'creating' => $this->creating,
            'from_ledger' => $this->fromLedger,
            'to_ledger' => $this->toLedger,
            'written' => $this->move->written,
            'movable' => $this->move->movable(),
            'movable_sum' => number_format($this->move->sum, 2, '.', ''),
            'transfers_left' => $this->move->transfers,
            'duplicates_left' => $this->move->duplicates,
            'take_over_from' => $this->takeOverFrom,
            'staged_to_write' => $this->stagedToWrite,
            'current_from' => $this->currentFrom,
            'new_from' => $this->newFrom,
            'date_changed' => $this->dateChanged,
            'currently_linked' => $this->currentlyLinked,
            'resettable' => $this->resettable,
        ];
    }
}
