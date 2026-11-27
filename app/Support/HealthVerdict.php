<?php

namespace App\Support;

use Illuminate\Support\Number;

/**
 * Which plan to pick, in a sentence, read off a comparison's results. "Plan"
 * here is any coverage choice — one plan for everyone or a stored mix — and
 * each is named by its own name.
 *
 * It says what the grid says and no more: the cheapest plan in each year the
 * user estimated, and whether the worst case agrees. It never weighs the three
 * levels against each other — that would need a probability nobody gave it —
 * so when the answer changes with the year, the verdict says where it changes
 * and leaves the bet to the reader. A tie names every plan in it.
 */
final readonly class HealthVerdict
{
    private const LEVELS = ['low' => 'a low', 'medium' => 'a likely', 'high' => 'a high'];

    private function __construct(
        public string $tone,
        public string $headline,
        public string $detail,
    ) {}

    public static function make(HealthComparisonResult $result): ?self
    {
        // Only the choices the household could make; a stored mix that no
        // longer adds up is listed with its problem and never recommended.
        $plans = $result->valid();

        if (count($plans) === 0) {
            return null;
        }

        if (count($plans) === 1) {
            $plan = reset($plans);

            return new self('info', 'Add another plan to compare.',
                $plan->name.' is the only plan here. Its costs are worked out below; a second plan is what turns them into a choice.');
        }

        $name = fn (array $ids) => self::names(array_map(fn (int $id) => $plans[$id]->name, $ids));
        $winners = [];
        foreach (array_keys(self::LEVELS) as $level) {
            $winners[$level] = $result->cheapest($level);
        }
        $worst = $result->cheapest('worst');

        $distinct = array_unique(array_map(fn (array $ids) => implode(',', $ids), $winners));

        if (count($distinct) === 1) {
            $ids = $winners['medium'];
            $margin = self::margin($result, 'medium');
            $everyYear = count($ids) === 1
                ? $name($ids).' costs least in every year you estimated'
                : $name($ids).' tie for the lowest cost in every year you estimated';

            if ($worst === $ids) {
                return new self('success', $everyYear.', and in the worst case too.',
                    $margin === null ? '' : 'In a likely year it saves '.Number::currency($margin).' over the next cheapest plan.');
            }

            return new self('info', $everyYear.'.',
                'If the year goes badly, though, '.$name($worst).' '.(count($worst) === 1 ? 'caps' : 'cap')
                .' what you could pay lower: the worst case is '.self::worstSpread($result, $worst, $ids).'.');
        }

        // The answer changes with the year: group the levels by who wins them.
        $groups = [];
        foreach ($winners as $level => $ids) {
            $groups[implode(',', $ids)]['ids'] = $ids;
            $groups[implode(',', $ids)]['levels'][] = self::LEVELS[$level];
        }
        $clauses = array_map(
            fn (array $group) => $name($group['ids']).' in '.self::names($group['levels'], 'or').' year',
            array_values($groups),
        );

        return new self('info', 'It depends on the year: '.implode('; ', $clauses).'.',
            'Worst case, '.$name($worst).' '.(count($worst) === 1 ? 'costs' : 'cost').' least — '
            .Number::currency($result->estimate($worst[0], 'worst')->net()).'. Weigh how likely a bad year is against what each plan saves you in a good one.');
    }

    /** How far the cheapest plan in a column is ahead of the next cheapest. */
    private static function margin(HealthComparisonResult $result, string $column): ?float
    {
        $nets = array_map(fn (int $id) => $result->estimate($id, $column)->net(), array_keys($result->valid()));
        sort($nets);

        return count($nets) < 2 || $nets[1] - $nets[0] < 0.005 ? null : round($nets[1] - $nets[0], 2);
    }

    /** "$9,800 against $12,100" — the worst-case winner beside the everyday winner. */
    private static function worstSpread(HealthComparisonResult $result, array $worst, array $everyday): string
    {
        return Number::currency($result->estimate($worst[0], 'worst')->net()).' against '
            .Number::currency($result->estimate($everyday[0], 'worst')->net());
    }

    /** @param list<string> $names */
    private static function names(array $names, string $joiner = 'and'): string
    {
        if (count($names) <= 1) {
            return implode('', $names);
        }
        $last = array_pop($names);

        return implode(', ', $names).' '.$joiner.' '.$last;
    }
}
