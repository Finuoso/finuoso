<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Contracts\Validation\Validator;

/**
 * The form half of a stocks/bonds/cash split, shared by every controller that
 * accepts one.
 *
 * There are three of them now — an account's mix, and a strategy's accumulation
 * and drawdown mixes — which is the point at which copying the same twenty lines
 * a third time stops being cheaper than naming them. All three obey exactly the
 * same two rules, and both are decisions rather than plumbing:
 *
 * **The sum is enforced here rather than left to PortfolioAllocation's
 * normalizing.** Normalizing is the right *degrade* for a blob already on disk —
 * a stored 99.99 from an old rounding must not make a projection throw — and the
 * wrong response to a form, where silently rescaling what somebody just typed
 * would tell them 60/30/20 was accepted as entered when it was stored as
 * 55/27/18. Same asymmetry the allocation rule records in
 * docs/retirement-rules.md.
 *
 * **Blank means null, and a zeroed mix is blank.** Three empty inputs are what a
 * form posts when nobody touched the fieldset, and three zeroes are what some
 * browsers make of them. Storing either as a real allocation would normalize to
 * all-cash — a claim the user did not make, and one that would quietly re-rate
 * everything the mix feeds.
 */
trait ValidatesAllocations
{
    /**
     * @return array<string, list<string>>
     */
    protected function allocationRules(string $key): array
    {
        return [
            $key => ['nullable', 'array'],
            // **nullable on the shares, not just on the array.** A reader who
            // types 60 and 40 and leaves cash empty has stated a complete mix;
            // rejecting it with "cash must be a number" is the form arguing with
            // an answer it understood. It also makes an untouched fieldset —
            // three blanks, which ConvertEmptyStringsToNull hands over as three
            // nulls — pass rather than fail on a question nobody was asked.
            // A null reads as zero in the total, which is what both
            // allocationStated() and the stored blob already mean by it.
            $key.'.*' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /**
     * Flag a *stated* mix that does not add up.
     *
     * A mix nobody stated is not an error — it is the ordinary state — and
     * "nobody stated it" has to mean exactly what normalizedAllocation() below
     * means by it, or the pair contradict each other. That is not hypothetical:
     * this check used to reject an array of three blanks, because three blanks
     * are a non-empty array summing to zero, while the normaliser was already
     * storing that same post as null. So an untouched fieldset was refused with
     * "must add up to 100%" on a form the user had not filled in — reachable
     * from the account modal by opening it and saving anything else.
     * stated() is now the one definition, and both read it.
     *
     * @param  mixed  $mix  whatever the request holds at $key
     */
    protected function checkAllocationSum(Validator $validator, mixed $mix, string $key, string $message): void
    {
        if (! is_array($mix) || ! $this->allocationStated($mix)) {
            return;
        }

        if (abs($this->allocationTotal($mix) - 100) > 0.01) {
            $validator->errors()->add($key, $message);
        }
    }

    /**
     * Null out an untouched fieldset, and cast a real one to floats.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizedAllocation(array $data, string $key): array
    {
        $mix = $data[$key] ?? null;

        $data[$key] = is_array($mix) && $this->allocationStated($mix)
            ? array_map(fn ($v) => is_numeric($v) ? (float) $v : 0.0, $mix)
            : null;

        return $data;
    }

    /**
     * Whether somebody actually answered. A total of zero is the test rather
     * than emptiness of the array, because the two ways a form says "I did not
     * fill this in" — three blanks and three zeroes — both sum to nothing, and a
     * portfolio holding zero of all three classes is not a thing to record.
     *
     * @param  array<array-key, mixed>  $mix
     */
    private function allocationStated(array $mix): bool
    {
        return $this->allocationTotal($mix) > 0;
    }

    /**
     * @param  array<array-key, mixed>  $mix
     */
    private function allocationTotal(array $mix): float
    {
        return array_sum(array_map(fn ($v) => is_numeric($v) ? (float) $v : 0.0, $mix));
    }
}
