<?php

namespace App\Http\Controllers;

use App\Models\PortfolioAccount;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A portfolio account's own settings: its name, group, threshold, cash and
 * note. Its holdings are PortfolioHoldingController's. Deleting removes them
 * with it, which the confirm says.
 */
class PortfolioAccountController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $account = PortfolioAccount::query()->create($this->validated($request) + [
            'sort_order' => (int) PortfolioAccount::forUser()->max('sort_order') + 1,
        ]);

        return redirect()->route('portfolio.accounts.show', $account)->with('status', 'Account added. Now list what it holds.');
    }

    public function update(Request $request, PortfolioAccount $account): RedirectResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
        $account->update($this->validated($request, $account));

        return redirect()->back()->with('status', 'Account updated.');
    }

    public function destroy(PortfolioAccount $account): RedirectResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
        $account->delete();

        return redirect()->route('portfolio.accounts')->with('status', 'Account deleted.');
    }

    private function validated(Request $request, ?PortfolioAccount $account = null): array
    {
        $request->replace(NumericInput::sanitizeFields($request->all(), ['trade_threshold_pct', 'cash']));

        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:80',
                Rule::unique('portfolio_accounts', 'name')->where('user_id', CurrentUser::id())->ignore($account?->id),
            ],
            'group_name' => ['nullable', 'string', 'max:40'],
            'trade_threshold_pct' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'cash' => ['nullable', 'numeric', 'min:0', 'max:100000000000'],
            'note' => ['nullable', 'string', 'max:5000'],
        ], ['name.unique' => 'You already have an account with that name.']);

        return [
            'name' => $data['name'],
            'group_name' => $data['group_name'] ?? null,
            'trade_threshold_pct' => $data['trade_threshold_pct'] ?? 2,
            'cash' => $data['cash'] ?? 0,
            'note' => $data['note'] ?? null,
        ];
    }
}
