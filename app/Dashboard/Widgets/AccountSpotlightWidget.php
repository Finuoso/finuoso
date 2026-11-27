<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\Account;
use App\Models\DashboardWidget;
use App\Support\CurrentUser;
use Illuminate\Validation\Rule;

class AccountSpotlightWidget extends WidgetType
{
    public function key(): string
    {
        return 'account-spotlight';
    }

    public function label(): string
    {
        return 'Account Spotlight';
    }

    public function description(): string
    {
        return 'One account up close: current and cleared balance plus its latest transactions.';
    }

    public function requiresAccounts(): bool
    {
        return true;
    }

    public function settingsRules(): array
    {
        return ['settings.account_id' => [
            'required', 'integer',
            Rule::exists('accounts', 'id')->where('user_id', CurrentUser::id()),
        ]];
    }

    public function configField(): ?string
    {
        return 'account_id';
    }

    public function configOptions(): array
    {
        return Account::forUser()->where('active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    public function title(DashboardWidget $widget): string
    {
        $account = $this->account($widget);

        return $account ? 'Account: '.$account->name : $this->label();
    }

    public function data(DashboardWidget $widget): array
    {
        $account = $this->account($widget);

        if (! $account) {
            return ['missing' => true];
        }

        return [
            'missing' => false,
            'account' => $account,
            'balance' => $account->currentBalance(),
            'cleared' => $account->clearedBalance(),
            'transactions' => $account->transactions()
                ->orderByDesc('date')->orderByDesc('id')->limit(5)->get(),
        ];
    }

    private function account(DashboardWidget $widget): ?Account
    {
        return Account::forUser()->find((int) $widget->setting('account_id'));
    }
}
