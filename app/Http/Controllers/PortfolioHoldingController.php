<?php

namespace App\Http\Controllers;

use App\Enums\AssetClass;
use App\Models\PortfolioAccount;
use App\Models\PortfolioHolding;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The holdings on an account's worksheet. Every figure is typed: the price
 * comes with the date it was read, because nothing here is fetched.
 */
class PortfolioHoldingController extends Controller
{
    public function store(Request $request, PortfolioAccount $account): RedirectResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);

        PortfolioHolding::query()->create($this->validated($request) + [
            'portfolio_account_id' => $account->id,
            'sort_order' => (int) PortfolioHolding::forUser()->where('portfolio_account_id', $account->id)->max('sort_order') + 1,
        ]);

        return redirect()->route('portfolio.accounts.show', $account)->with('status', 'Holding added.');
    }

    public function update(Request $request, PortfolioHolding $holding): RedirectResponse
    {
        abort_unless($holding->user_id === CurrentUser::id(), 404);
        $holding->update($this->validated($request));

        return redirect()->route('portfolio.accounts.show', $holding->portfolio_account_id)->with('status', 'Holding updated.');
    }

    public function destroy(PortfolioHolding $holding): RedirectResponse
    {
        abort_unless($holding->user_id === CurrentUser::id(), 404);
        $holding->delete();

        return redirect()->route('portfolio.accounts.show', $holding->portfolio_account_id)->with('status', 'Holding removed.');
    }

    private function validated(Request $request): array
    {
        $request->replace(NumericInput::sanitizeFields($request->all(), ['shares', 'price', 'cost_per_share', 'target_pct']));

        $data = $request->validate([
            'sleeve' => ['required', 'string', 'max:40'],
            'asset_class' => ['required', Rule::enum(AssetClass::class)],
            'symbol' => ['nullable', 'string', 'max:16', 'regex:/^[A-Za-z0-9.\-\/ ]+$/'],
            'name' => ['required', 'string', 'max:80'],
            'shares' => ['required', 'numeric', 'min:0', 'max:1000000000000'],
            'price' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'cost_per_share' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'target_pct' => ['required', 'numeric', 'min:0', 'max:100'],
            'price_on' => ['nullable', 'date'],
        ], [
            'symbol.regex' => 'A symbol is letters, digits, dots and dashes.',
            'price.gt' => 'Enter the price per share. A fund with no price per share can use 1, with its value as the shares.',
        ]);

        return [
            'sleeve' => trim($data['sleeve']),
            'asset_class' => $data['asset_class'],
            'symbol' => isset($data['symbol']) ? strtoupper(trim($data['symbol'])) : null,
            'name' => $data['name'],
            'shares' => $data['shares'],
            'price' => $data['price'],
            'cost_per_share' => $data['cost_per_share'] ?? null,
            'target_pct' => $data['target_pct'],
            'price_on' => $data['price_on'] ?? null,
        ];
    }
}
