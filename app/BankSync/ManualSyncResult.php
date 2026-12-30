<?php

namespace App\BankSync;

/** What a press of Sync now came to: exactly one of these is set. The sentences are for the connection's owner. */
final readonly class ManualSyncResult
{
    public function __construct(
        public ?SyncReport $report = null,
        /** The fetch outlasted the request, and the queue has it. */
        public bool $queued = false,
        /** The connection is not one that can sync: it needs its owner, or its provider is switched off. */
        public ?string $refused = null,
        /** The provider's own interval has not passed. */
        public ?string $tooSoon = null,
        public ?string $failed = null,
    ) {}

    public function problem(): ?string
    {
        return $this->refused ?? $this->tooSoon ?? $this->failed;
    }
}
