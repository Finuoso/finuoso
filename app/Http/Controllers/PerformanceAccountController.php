<?php

namespace App\Http\Controllers;

use App\Models\PerformanceAccount;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The accounts the investment performance tool follows. What an account did is
 * PerformanceMonthController's; this only names it. Deleting removes every month
 * with it, which the confirm says; archiving stops listing an account and keeps
 * its history.
 */
class PerformanceAccountController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        PerformanceAccount::query()->create($this->validated($request) + [
            'sort_order' => (int) PerformanceAccount::forUser()->max('sort_order') + 1,
        ]);

        return redirect()->back()->with('status', 'Account added.');
    }

    public function update(Request $request, PerformanceAccount $account): RedirectResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        if ($request->has('archived')) {
            $account->update(['archived_at' => $request->boolean('archived') ? now() : null]);

            return redirect()->back()->with('status', $account->isArchived() ? 'Account archived.' : 'Account restored.');
        }

        $account->update($this->validated($request, $account));

        return redirect()->back()->with('status', 'Account updated.');
    }

    public function destroy(PerformanceAccount $account): RedirectResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
        $account->delete();

        return redirect()->back()->with('status', 'Account deleted.');
    }

    private function validated(Request $request, ?PerformanceAccount $account = null): array
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:80',
                Rule::unique('performance_accounts', 'name')->where('user_id', CurrentUser::id())->ignore($account?->id),
            ],
            'strategy' => ['nullable', 'string', 'max:80'],
            'is_benchmark' => ['nullable', 'boolean'],
        ], ['name.unique' => 'You already have an account with that name.']);

        return [
            'name' => $data['name'],
            'strategy' => $data['strategy'] ?? null,
            'is_benchmark' => $request->boolean('is_benchmark'),
        ];
    }
}
