<?php

namespace Database\Factories;

use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\InsuranceScenario;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class InsuranceLineItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'scenario_id' => InsuranceScenario::factory(),
            'name' => fake()->words(2, true),
            'kind' => fake()->randomElement(InsuranceLineItemKind::cases()),
            'base_amount' => fake()->randomFloat(2, 5000, 100000),
            'growth_pct' => fake()->randomFloat(2, 0, 5),
            'sort_order' => fake()->numberBetween(0, 20),
        ];
    }

    public function costAtDeath(): static
    {
        return $this->state(['kind' => InsuranceLineItemKind::CostAtDeath]);
    }

    public function liability(): static
    {
        return $this->state(['kind' => InsuranceLineItemKind::Liability]);
    }

    public function ongoing(): static
    {
        return $this->state(['kind' => InsuranceLineItemKind::OngoingCost]);
    }

    public function asset(): static
    {
        return $this->state(['kind' => InsuranceLineItemKind::Asset]);
    }

    public function alternateIncome(): static
    {
        return $this->state(['kind' => InsuranceLineItemKind::AlternateIncome]);
    }

    public function linkedToDebt(DebtAccount $debt): static
    {
        return $this->state([
            'linked_type' => InsuranceLineItemLink::DebtAccount,
            'linked_id' => $debt->id,
        ]);
    }

    public function linkedToAccount(Account $account): static
    {
        return $this->state([
            'linked_type' => InsuranceLineItemLink::Account,
            'linked_id' => $account->id,
        ]);
    }

    public function linkedToRetirementTotal(): static
    {
        return $this->state([
            'linked_type' => InsuranceLineItemLink::RetirementTotal,
            'linked_id' => null,
        ]);
    }
}
