<?php

namespace App\Support;

use App\Enums\CostShareRule;
use App\Enums\HealthService;

/**
 * A plan's whole benefits table — what it does with each medical service —
 * read off the `health_plans.benefits` JSON column.
 *
 * A missing row reads as the service's default rule, which is what lets a plan
 * be saved before every row has been looked at and lets a service added to the
 * enum later reach every stored plan without a migration. Unknown keys and
 * unknown rules are dropped rather than thrown on, for the same reason
 * ViewPreference tolerates a stale stored value: a row nobody can act on is
 * not worth a 500. Dental and vision never have a row; they are always
 * NotCovered, whatever the column says.
 */
final readonly class HealthBenefits
{
    /** @param array<string, CostShare> $rows */
    private function __construct(private array $rows) {}

    /** @param array<string, mixed>|null $stored */
    public static function fromArray(?array $stored): self
    {
        $rows = [];

        foreach (HealthService::medical() as $service) {
            $row = $stored[$service->value] ?? null;
            $rule = is_array($row) ? CostShareRule::tryFrom((string) ($row['rule'] ?? '')) : null;

            if ($rule !== null) {
                $rows[$service->value] = CostShare::make(
                    $rule,
                    isset($row['copay']) && is_numeric($row['copay']) ? (float) $row['copay'] : null,
                    isset($row['coinsurance_pct']) && is_numeric($row['coinsurance_pct']) ? (float) $row['coinsurance_pct'] : null,
                );
            }
        }

        return new self($rows);
    }

    public static function defaults(): self
    {
        return new self([]);
    }

    public function for(HealthService $service): CostShare
    {
        if (! $service->coveredByMedicalPlan()) {
            return CostShare::make(CostShareRule::NotCovered);
        }

        return $this->rows[$service->value] ?? CostShare::make($service->defaultRule());
    }

    /**
     * The rows that say something the default would not — what a plan card
     * lists, so a plan reads as its headline figures plus its exceptions.
     *
     * @return array<string, CostShare>
     */
    public function exceptions(): array
    {
        $out = [];

        foreach (HealthService::medical() as $service) {
            $row = $this->for($service);
            if (! $row->equals(CostShare::make($service->defaultRule()))) {
                $out[$service->value] = $row;
            }
        }

        return $out;
    }

    /**
     * Every medical row, normalized, for storage: a complete map is what makes
     * a copied or duplicated plan an exact copy.
     *
     * @return array<string, array{rule: string, copay: ?float, coinsurance_pct: ?float}>
     */
    public function toArray(): array
    {
        $out = [];

        foreach (HealthService::medical() as $service) {
            $out[$service->value] = $this->for($service)->toArray();
        }

        return $out;
    }
}
