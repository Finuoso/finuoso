<?php

namespace App\Support;

use App\Models\DebtAccount;
use App\Models\SavingsGoal;

/**
 * One close-out, as the user described it.
 *
 * A savings goal that has served its purpose, a debt that has been paid off, or
 * — the case this feature exists for — both at once, because the goal's money is
 * what paid the debt. Model-free apart from the two records it names, readonly,
 * and validated by the controller before it is built: the service trusts it.
 *
 * `$alreadyPaid` is the only field that decides whether anything is written to
 * enactment_items, and it is deliberately a question rather than an inference.
 * The app cannot tell somebody recording a payment they made last Tuesday from
 * somebody about to make one, and guessing either way produces a lie: a
 * follow-up for a payment already gone out, or silence about figures the world
 * has not caught up with. It is only ever asked when a debt is named — see
 * App\Enactment\CloseoutEnactment for why a goal closing alone emits nothing.
 */
final readonly class CloseoutRequest
{
    public function __construct(
        /** The goal being finished, if one is. */
        public ?SavingsGoal $goal,
        /** The debt being paid off, if one is. */
        public ?DebtAccount $debt,
        /**
         * What left the goal, or what cleared the debt, or both where the two
         * are one payment. Zero is legitimate: "I am just closing this, the
         * money is staying where it is."
         */
        public float $amount,
        /** Whether the money has already moved in the world. */
        public bool $alreadyPaid,
        /** Where anything over the amount goes. Manual, open goals only. */
        public ?SavingsGoal $leftoverTo = null,
        /** What the money went to, frozen onto the closed goal. */
        public ?string $note = null,
    ) {}

    /** The joint case: one act closing both records. */
    public function isJoint(): bool
    {
        return $this->goal !== null && $this->debt !== null;
    }

    /**
     * Whether there is a counterparty at all. The one test
     * App\Enactment\CloseoutEnactment needs, and the one the modal reads to
     * decide whether to ask about timing.
     */
    public function hasCounterparty(): bool
    {
        return $this->debt !== null;
    }
}
