<?php

namespace App\Support;

use App\Enums\BulkAction;
use App\Enums\BulkSkipReason;
use Illuminate\Support\Str;

/**
 * What a bulk edit actually did.
 *
 * The whole reason this is a value object rather than an int is the middle
 * outcome. A batch of fifty dining rows holding two transfers and a split has
 * three possible answers, and two of them are wrong: refusing all fifty because
 * three cannot take the action punishes the reader for the shape of their own
 * data, and applying forty-seven while reporting fifty is a lie that surfaces
 * weeks later as a category that never took. So partial application is the
 * normal case and it is **always named** — what happened, and what did not, and
 * why not.
 *
 * The note is a second kind of surprise: a delete that reached a row the reader
 * could not see. Removing one leg of a transfer removes its peer, which lives
 * in another account's ledger, so the number of rows that disappeared is larger
 * than the number selected. Saying so is cheaper than the support question.
 */
final readonly class BulkEditResult
{
    /**
     * @param  array<string, int>  $skipped  counts keyed by BulkSkipReason value
     */
    public function __construct(
        public BulkAction $action,
        public int $applied,
        public array $skipped = [],
        public ?string $note = null,
    ) {}

    public function skippedCount(): int
    {
        return array_sum($this->skipped);
    }

    /**
     * One sentence, in the reader's terms rather than the schema's.
     *
     * "Categorized 47 transactions · skipped 3 (2 transfers, 1 split)"
     * "Deleted 5 transactions · 1 transfer also removed its matching entry"
     * "Nothing to change · skipped 2 (2 transfers)"
     */
    public function message(): string
    {
        $parts = [
            $this->applied === 0
                ? 'Nothing to change'
                : $this->action->verb().' '.$this->applied.' '.Str::plural('transaction', $this->applied),
        ];

        if ($this->skipped !== []) {
            $named = implode(', ', array_map(
                fn (string $reason, int $count) => BulkSkipReason::from($reason)->label($count),
                array_keys($this->skipped),
                $this->skipped,
            ));

            $parts[] = 'skipped '.$this->skippedCount().' ('.$named.')';
        }

        if ($this->note !== null) {
            $parts[] = $this->note;
        }

        return implode(' · ', $parts);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'applied' => $this->applied,
            'skipped' => (object) $this->skipped,
            'message' => $this->message(),
        ];
    }
}
