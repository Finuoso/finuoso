<?php

namespace App\Http\Controllers;

use App\Enums\AssetClass;
use App\Models\PortfolioAccount;
use App\Portfolio\PortfolioBook;
use App\Portfolio\RebalanceCalculator;
use App\Support\CurrentUser;
use Illuminate\View\View;

/**
 * The portfolio tool's read pages (docs/portfolio-rules.md): the allocation
 * Overview, the list of accounts, and one account's rebalancing worksheet.
 */
class PortfolioController extends Controller
{
    public function index(RebalanceCalculator $calculator): View
    {
        return view('portfolio.index', ['book' => PortfolioBook::load($calculator)]);
    }

    public function accounts(RebalanceCalculator $calculator): View
    {
        return view('portfolio.accounts', ['book' => PortfolioBook::load($calculator)]);
    }

    public function show(RebalanceCalculator $calculator, PortfolioAccount $account): View
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
        $book = PortfolioBook::load($calculator);

        return view('portfolio.show', [
            'book' => $book,
            'account' => $book->accounts->firstWhere('id', $account->id),
            'rebalance' => $book->rebalances[$account->id],
            'classes' => AssetClass::cases(),
        ]);
    }
}
