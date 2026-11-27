<?php

namespace App\Support;

use App\Enums\LimitState;
use Illuminate\Support\Number;

/**
 * One measured figure against the ceiling it will eventually hit, with a state
 * saying how close that is. See docs/status-reporting.md.
 *
 * The status page's answer to "are we approaching any limits we need to be
 * concerned about" is a list of these rather than a wall of raw counters,
 * because a raw counter requires the reader to already know what a bad value
 * looks like — which is exactly the knowledge an operator opens this page to
 * avoid needing at 2am.
 *
 * A watch with a null ceiling is legitimate and common: some figures are worth
 * reporting without having any limit to compare against (rows in a table whose
 * growth matters only as a trend). Such a watch is always Ok and renders its
 * value with no bar.
 */
final class LimitWatch
{
    /**
     * @param  string  $unit  'bytes', 'percent', 'count' — how to render value and ceiling
     * @param  bool  $inverted  true when a *low* value is the bad one (a cache hit rate)
     */
    private function __construct(
        public readonly string $name,
        public readonly float $value,
        public readonly ?float $ceiling,
        public readonly string $unit,
        public readonly bool $inverted,
        public readonly ?string $note,
    ) {}

    public static function make(
        string $name,
        float $value,
        ?float $ceiling = null,
        string $unit = 'count',
        bool $inverted = false,
        ?string $note = null,
    ): self {
        return new self($name, $value, $ceiling, $unit, $inverted, $note);
    }

    /**
     * How full this is, 0..1 — or null when there is nothing to be full of.
     *
     * An inverted watch measures headroom rather than usage: a 99.4% buffer
     * pool hit rate against a 99% floor is not "99% full", it is comfortable.
     * Reporting the raw ratio for those would paint every healthy cache red.
     */
    public function ratio(): ?float
    {
        if ($this->ceiling === null || $this->ceiling <= 0.0) {
            return null;
        }

        if ($this->inverted) {
            // Distance from the floor, scaled by how far below it you could
            // fall. A value at or above the floor is empty; at zero it is full.
            return max(0.0, min(1.0, ($this->ceiling - $this->value) / $this->ceiling));
        }

        return max(0.0, min(1.0, $this->value / $this->ceiling));
    }

    /**
     * Thresholds are 75% and 90% of the ceiling. Deliberately constants rather
     * than config: unlike the ceilings themselves — which are facts about this
     * deployment and live in config/finuoso.php — "three quarters of the way
     * there is worth a glance" is a property of how humans read a bar, and the
     * same in every deployment.
     */
    public function state(): LimitState
    {
        $ratio = $this->ratio();

        if ($ratio === null) {
            return LimitState::Ok;
        }

        return match (true) {
            $ratio >= 0.90 => LimitState::Critical,
            $ratio >= 0.75 => LimitState::Watch,
            default => LimitState::Ok,
        };
    }

    public function formattedValue(): string
    {
        return $this->format($this->value);
    }

    public function formattedCeiling(): ?string
    {
        return $this->ceiling === null ? null : $this->format($this->ceiling);
    }

    private function format(float $figure): string
    {
        return match ($this->unit) {
            'bytes' => Bytes::human($figure),
            'percent' => Number::format($figure, maxPrecision: 2).'%',
            default => Number::format($figure),
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'value' => $this->value,
            'ceiling' => $this->ceiling,
            'unit' => $this->unit,
            'state' => $this->state()->value,
            'note' => $this->note,
        ];
    }
}
