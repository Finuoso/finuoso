<?php

namespace App\BankSync;

/**
 * What one sync of one connection did, for the console and the log. A skipped
 * or failed sync says why and counts nothing.
 */
final readonly class SyncReport
{
    /**
     * @param  list<string>  $warnings
     */
    public function __construct(
        public ?string $skipped = null,
        public ?string $failed = null,
        public int $accounts = 0,
        public int $fetched = 0,
        public int $written = 0,
        public int $held = 0,
        public int $vanished = 0,
        public array $warnings = [],
        /** The provider is still gathering the connection's history: the sync saved what it got and is tried again shortly. */
        public bool $historyPending = false,
    ) {}

    public static function skipped(string $reason): self
    {
        return new self(skipped: $reason);
    }

    public static function failed(string $reason): self
    {
        return new self(failed: $reason);
    }

    public function succeeded(): bool
    {
        return $this->skipped === null && $this->failed === null;
    }

    public function summary(): string
    {
        return match (true) {
            $this->skipped !== null => "skipped: {$this->skipped}",
            $this->failed !== null => "failed: {$this->failed}",
            default => sprintf(
                '%d accounts, %d fetched, %d written, %d held for review, %d vanished',
                $this->accounts, $this->fetched, $this->written, $this->held, $this->vanished,
            ).($this->historyPending ? ', history still arriving' : ''),
        };
    }
}
