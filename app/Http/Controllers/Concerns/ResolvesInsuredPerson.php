<?php

namespace App\Http\Controllers\Concerns;

use App\Models\InsuredPerson;
use App\Models\Situation;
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

    /**
     * The people the reader's situation names who are not on the list yet, as
     * ways into the picker's name box. The situation keeps no names, so each
     * carries a starting one to type over: the account's own name for the
     * reader, and what health insurance calls the others.
     *
     * @param  Collection<int, InsuredPerson>  $people
     * @return list<array{label: string, name: string}>
     */
    protected function insuredSuggestions(Collection $people): array
    {
        $situation = Situation::current();
        $you = mb_substr(trim((string) CurrentUser::get()->name), 0, 60);
        $suggestions = [['label' => 'You', 'name' => $you === '' ? 'You' : $you]];

        if ($situation->hasPartner()) {
            $suggestions[] = ['label' => 'Your partner', 'name' => 'Partner'];
        }

        foreach ($situation->childLabels() as $child) {
            $suggestions[] = ['label' => 'Your child, '.lcfirst(mb_substr($child, 6)), 'name' => $child];
        }

        $known = $people->map(fn (InsuredPerson $person) => mb_strtolower($person->name))->all();

        return array_values(array_filter(
            $suggestions,
            fn (array $suggestion) => ! in_array(mb_strtolower($suggestion['name']), $known, true),
        ));
    }
}
