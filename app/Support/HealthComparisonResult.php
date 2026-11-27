<?php

namespace App\Support;

use App\Enums\HealthUsageLevel;

/**
 * Every coverage choice in a comparison costed at each level of care and in
 * the worst case — the grid the Overview ranks, the care tab's strip repaints
 * from and the verdict reads. A choice is a plan for everyone or a stored mix
 * of plans (HealthCoverageChoice); one that is not a valid way to enroll is
 * still costed and listed, but never named cheapest.
 */
final readonly class HealthComparisonResult
{
    public const COLUMNS = ['low', 'medium', 'high', 'worst'];

    /**
     * @param  array<int, HealthCoverageChoice>  $choices  keyed by id, in display order
     * @param  array<int, array<string, HealthPlanEstimate>>  $estimates  choice id => column => estimate
     * @param  array<int, list<HealthPlanWarning>>  $warnings  choice id => warnings
     */
    private function __construct(
        public array $choices,
        public array $estimates,
        public array $warnings,
        public int $memberCount,
        public ?HealthAccountLimits $limits,
    ) {}

    public static function make(array $choices, array $estimates, array $warnings, int $memberCount, ?HealthAccountLimits $limits): self
    {
        return new self($choices, $estimates, $warnings, $memberCount, $limits);
    }

    public function isEmpty(): bool
    {
        return $this->choices === [];
    }

    public function estimate(int $choiceId, string $column): HealthPlanEstimate
    {
        return $this->estimates[$choiceId][$column];
    }

    /**
     * The choices the household could actually make, keyed by id — the ones
     * the verdict, the charts and the simulation compare.
     *
     * @return array<int, HealthCoverageChoice>
     */
    public function valid(): array
    {
        return array_filter($this->choices, fn (HealthCoverageChoice $choice) => $choice->isValid());
    }

    /**
     * The choices costing least in one column. More than one when they tie to
     * the cent: a verdict that picks a winner out of a tie is making something up.
     *
     * @return list<int>
     */
    public function cheapest(string $column): array
    {
        $nets = [];
        foreach (array_keys($this->valid()) as $id) {
            $nets[$id] = $this->estimates[$id][$column]->net();
        }
        if ($nets === []) {
            return [];
        }
        $min = min($nets);

        return array_keys(array_filter($nets, fn (float $net) => abs($net - $min) < 0.005));
    }

    public function isCheapest(int $choiceId, string $column): bool
    {
        return count($this->valid()) > 1 && in_array($choiceId, $this->cheapest($column), true);
    }

    /**
     * The shape the care tab's results strip repaints from.
     *
     * @return array{plans: list<array{id: int, name: string, columns: array<string, array{net: float, oop: float, cheapest: bool}>}>}
     */
    public function toArray(): array
    {
        $plans = [];

        foreach ($this->choices as $id => $choice) {
            $columns = [];
            foreach (self::COLUMNS as $column) {
                $estimate = $this->estimate($id, $column);
                $columns[$column] = [
                    'net' => $estimate->net(),
                    'oop' => $estimate->careCost(),
                    'cheapest' => $this->isCheapest($id, $column),
                ];
            }
            // Who the care cost falls on, per level — the Care estimate tab's
            // per-person chart repaints from this after every saved count. The
            // worst case is left out: it reads no counts, so it has no people.
            $people = [];
            foreach (HealthUsageLevel::cases() as $level) {
                $people[$level->value] = (object) $this->estimate($id, $level->value)->byMember();
            }
            $plans[] = ['id' => $id, 'name' => $choice->name, 'columns' => $columns, 'people' => $people];
        }

        return ['plans' => $plans];
    }
}
