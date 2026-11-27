<?php

namespace App\Http\Controllers;

use App\Enums\HealthMemberRole;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Who a comparison covers. The count matters beyond the names: two or more
 * people on one plan put it on its family figures, and whether each is an
 * adult or a child decides which premium tier that plan charges. Removing a
 * person removes their care needs with them.
 */
class HealthMemberController extends Controller
{
    public function store(Request $request, HealthComparison $comparison): RedirectResponse
    {
        abort_unless($comparison->user_id === CurrentUser::id(), 404);

        HealthMember::query()->create($this->validated($request, $comparison) + [
            'comparison_id' => $comparison->id,
            'sort_order' => (int) $comparison->members()->max('sort_order') + 1,
        ]);

        return redirect()->back()->with('status', 'Person added.');
    }

    public function update(Request $request, HealthMember $member): RedirectResponse
    {
        abort_unless($member->user_id === CurrentUser::id(), 404);
        $member->update($this->validated($request, $member->comparison, $member));

        return redirect()->back()->with('status', 'Person updated.');
    }

    public function destroy(HealthMember $member): RedirectResponse
    {
        abort_unless($member->user_id === CurrentUser::id(), 404);
        $member->delete();

        return redirect()->back()->with('status', 'Person removed.');
    }

    private function validated(Request $request, HealthComparison $comparison, ?HealthMember $member = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('health_members', 'name')->where('comparison_id', $comparison->id)->ignore($member?->id),
            ],
            'role' => ['sometimes', Rule::enum(HealthMemberRole::class)],
        ], ['name.unique' => 'Someone in this comparison already has that name.']);
    }
}
