<?php

namespace App\Http\Controllers;

use App\Enums\GivingCauseKind;
use App\Models\GivingCause;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The causes themselves, through the cause modal (the modal-form contract).
 * What a cause gets each year is GivingAllocationController's; this only names
 * it. Deleting removes every year's amount with it, which the confirm says;
 * archiving is the way to stop listing a cause and keep its history.
 */
class GivingCauseController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        GivingCause::query()->create($this->validated($request) + [
            'sort_order' => (int) GivingCause::forUser()->max('sort_order') + 1,
        ]);

        return redirect()->back()->with('status', 'Cause added.');
    }

    public function update(Request $request, GivingCause $cause): RedirectResponse
    {
        abort_unless($cause->user_id === CurrentUser::id(), 404);

        if ($request->has('archived')) {
            $cause->update(['archived_at' => $request->boolean('archived') ? now() : null]);

            return redirect()->back()->with('status', $cause->isArchived() ? 'Cause archived.' : 'Cause restored.');
        }

        $cause->update($this->validated($request, $cause));

        return redirect()->back()->with('status', 'Cause updated.');
    }

    public function destroy(GivingCause $cause): RedirectResponse
    {
        abort_unless($cause->user_id === CurrentUser::id(), 404);
        $cause->delete();

        return redirect()->back()->with('status', 'Cause deleted.');
    }

    private function validated(Request $request, ?GivingCause $cause = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:80',
                Rule::unique('giving_causes', 'name')->where('user_id', CurrentUser::id())->ignore($cause?->id),
            ],
            'kind' => ['required', Rule::enum(GivingCauseKind::class)],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['name.unique' => 'You already have a cause with that name.']);
    }
}
