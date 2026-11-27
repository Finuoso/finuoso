<?php

namespace App\Http\Controllers\Concerns;

use App\Models\InsuredPerson;
use App\Support\CurrentUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Both the scenario modal and the policy modal ask "who is this for?" the same
 * way — a picker of the user's people plus a "someone else" name — so both
 * resolve it the same way here rather than each growing its own copy.
 */
trait ResolvesInsuredPerson
{
    protected function resolveInsuredId(Request $request): int
    {
        // The picker posts this sentinel when "Someone else…" is chosen, with the
        // typed name alongside it. Normalize it away before validation, or the
        // integer rule rejects the very case the option exists for.
        if ($request->input('insured_id') === '__new') {
            $request->merge(['insured_id' => null]);
        }

        $validated = $request->validate([
            'insured_id' => [
                'nullable', 'integer',
                Rule::exists('insured_people', 'id')->where('user_id', CurrentUser::id()),
            ],
            'insured_name' => ['nullable', 'string', 'max:60'],
        ]);

        if (! empty($validated['insured_id'])) {
            return (int) $validated['insured_id'];
        }

        $name = trim((string) ($validated['insured_name'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages([
                'insured_id' => 'Choose who this is for, or add a new person.',
            ]);
        }

        // Matched case-insensitively on purpose: MySQL's default collation
        // already is, SQLite's is not, and "Bryan" / "bryan" being two people is
        // how a scenario ends up silently finding no coverage.
        $existing = InsuredPerson::forUser()
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->first();

        return $existing?->id ?? InsuredPerson::query()->create(['name' => $name])->id;
    }

    /** @return Collection<int, InsuredPerson> */
    protected function insuredPeople()
    {
        return InsuredPerson::forUser()->orderBy('name')->get();
    }
}
