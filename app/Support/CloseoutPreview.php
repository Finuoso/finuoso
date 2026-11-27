<?php

namespace App\Support;

/**
 * Every change a close-out would make, before any of it is written.
 *
 * The safety for a one-way write, which is DebtPlanApplier's own answer: there
 * is no undo and no snapshot, so the whole of it is rendered line by line into
 * the confirm first. Unlike that one, the lines here depend on what the user has
 * typed, so this is fetched from the preview endpoint as the modal is filled in
 * rather than rendered with the page — which is also what keeps the figures the
 * modal quotes and the figures the service writes one answer rather than two.
 *
 * Every amount is already rounded. `toArray()` is what the endpoint returns and
 * what resources/js/closeout.js draws; nothing here formats currency, because
 * the browser half has the reader's own locale and x-money does not run there.
 */
final readonly class CloseoutPreview
{
    private function __construct(
        /** @var list<array{label: string, from: float, to: float}> */
        public array $lines,
        /** What is left in the goal once the amount has gone out. */
        public float $leftover,
        /** Where the leftover was directed, if anywhere. */
        public ?string $leftoverTo,
        /** Linked accounts a closing goal would be detached from. */
        public array $linksReleased,
        /** The monthly payment a closing debt stops claiming. Null when no debt. */
        public ?float $freedPayment,
        /** Whether this close-out will write a follow-up. */
        public bool $writesFollowUp,
        /** Why it will not, when it will not. Null when it will. */
        public ?string $noFollowUpReason,
    ) {}

    /**
     * @param  list<array{label: string, from: float, to: float}>  $lines
     * @param  list<string>  $linksReleased
     */
    public static function of(
        array $lines,
        float $leftover,
        ?string $leftoverTo,
        array $linksReleased,
        ?float $freedPayment,
        bool $writesFollowUp,
        ?string $noFollowUpReason,
    ): self {
        return new self(
            $lines,
            round($leftover, 2),
            $leftoverTo,
            $linksReleased,
            $freedPayment === null ? null : round($freedPayment, 2),
            $writesFollowUp,
            $noFollowUpReason,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'lines' => array_map(fn (array $line) => [
                'label' => $line['label'],
                'from' => Money::plain($line['from']),
                'to' => Money::plain($line['to']),
            ], $this->lines),
            'leftover' => Money::plain($this->leftover),
            'leftover_to' => $this->leftoverTo,
            'links_released' => $this->linksReleased,
            'freed_payment' => $this->freedPayment === null ? null : Money::plain($this->freedPayment),
            'writes_follow_up' => $this->writesFollowUp,
            'no_follow_up_reason' => $this->noFollowUpReason,
        ];
    }
}
