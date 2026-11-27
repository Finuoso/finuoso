<?php

namespace App\Support;

use Illuminate\Support\Number;

/**
 * Every what-if event under every plan, on top of each of the household's
 * three years — the Overview's "If something happens" table, and the
 * sentence each row carries. Built by HealthScenarioRunner.
 *
 * Which plan wins is read on the **whole year with the event in it**, not on
 * the extra: a plan can add the least for a baby and still cost the most
 * overall. The extra is what the row prints, because it is the part the event
 * is answerable for.
 */
final readonly class HealthScenarioOutcome
{
    /**
     * @param  list<array{id: int, name: string, member: string, billed: float, chance: ?float, levels: array<string, array<int, array{net: float, extra: float}>>}>  $events
     * @param  array<int, string>  $planNames
     */
    private function __construct(public array $events, public array $planNames) {}

    public static function make(array $events, array $planNames): self
    {
        return new self($events, $planNames);
    }

    public function isEmpty(): bool
    {
        return $this->events === [];
    }

    /** @return list<int> the plans whose year with this event costs least */
    public function cheapest(array $event, string $level): array
    {
        $nets = array_map(fn (array $cell) => $cell['net'], $event['levels'][$level]);
        $min = min($nets);

        return array_keys(array_filter($nets, fn (float $net) => $net <= $min + 0.005));
    }

    /** "Having a baby: HDHP costs least, $1,900 more than your Medium year." */
    public function sentence(array $event, string $level): string
    {
        $label = ucfirst($level);
        if (count($this->planNames) === 1) {
            $only = array_key_first($this->planNames);

            return "{$event['name']}: {$this->money($event['levels'][$level][$only]['extra'])} more than your {$label} year.";
        }

        $winners = $this->cheapest($event, $level);
        $names = array_map(fn (int $id) => $this->planNames[$id], $winners);
        $who = count($names) === 1 ? $names[0].' costs' : implode(' and ', $names).' (tied) cost';
        $extra = $event['levels'][$level][$winners[0]]['extra'];

        return "{$event['name']}: {$who} least, {$this->money($extra)} more than your {$label} year.";
    }

    /** @return array{plans: list<array{id: int, name: string}>, events: list<array<string, mixed>>} */
    public function toArray(): array
    {
        $plans = [];
        foreach ($this->planNames as $id => $name) {
            $plans[] = ['id' => $id, 'name' => $name];
        }

        return [
            'plans' => $plans,
            'events' => array_map(function (array $event) {
                $levels = [];
                foreach ($event['levels'] as $level => $cells) {
                    $winners = $this->cheapest($event, $level);
                    $levels[$level] = [
                        'sentence' => $this->sentence($event, $level),
                        'cells' => collect($cells)->map(fn (array $cell, int $id) => $cell + [
                            'cheapest' => count($this->planNames) > 1 && in_array($id, $winners, true),
                        ])->all(),
                    ];
                }

                return ['id' => $event['id'], 'name' => $event['name'], 'member' => $event['member'], 'billed' => $event['billed'], 'chance' => $event['chance'], 'levels' => $levels];
            }, $this->events),
        ];
    }

    private function money(float $amount): string
    {
        return Number::currency(round($amount), precision: 0);
    }
}
