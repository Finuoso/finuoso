<?php

namespace App\Models;

use App\Enums\HealthService;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * A what-if event on a comparison — "Sam breaks an arm", "having a baby" — as
 * the care it would bring: a few services, each with a count and a billed
 * price, all on one person. Built by the user; the templates offer a shape and
 * never a price. An optional yearly chance lets the simulation draw it into
 * some of its years. See the what-if rule in docs/health-insurance-rules.md.
 */
class HealthScenario extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['comparison_id', 'member_id', 'name', 'items', 'chance_pct', 'sort_order', 'note'];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'chance_pct' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    public function comparison(): BelongsTo
    {
        return $this->belongsTo(HealthComparison::class, 'comparison_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(HealthMember::class, 'member_id');
    }

    /** @return list<array{name: string, service: HealthService, unit_cost: float, count: int}> */
    public function lines(): array
    {
        return array_map(fn (array $item) => [
            'name' => (string) $item['name'],
            'service' => HealthService::from($item['service']),
            'unit_cost' => (float) $item['unit_cost'],
            'count' => (int) $item['count'],
        ], $this->items ?? []);
    }

    /** Everything the event would bill, before any plan has its say. */
    public function billed(): float
    {
        return round(array_sum(array_map(fn (array $line) => $line['unit_cost'] * $line['count'], $this->lines())), 2);
    }

    /**
     * The event as care needs the calculator can adjudicate beside the
     * household's own — unsaved, with negative ids so they never collide with
     * a real need's, the same count at every level, and no per-plan prices.
     * The chart, the what-if table and the simulation all read the event
     * through here.
     *
     * @return Collection<int, HealthCareNeed>
     */
    public function needs(?HealthMember $member = null): Collection
    {
        $member ??= $this->member;

        return collect($this->lines())->values()->map(function (array $line, int $i) use ($member) {
            $need = new HealthCareNeed([
                'name' => $line['name'],
                'service' => $line['service'],
                'low_count' => $line['count'],
                'medium_count' => $line['count'],
                'high_count' => $line['count'],
                'sort_order' => 1000 + $i,
            ]);
            $need->mergeCasts(['unit_cost' => 'float']);
            $need->unit_cost = $line['unit_cost'];
            $need->id = -100 * ($this->id ?? 0) - $i - 1;
            $need->member_id = $member->id;
            $need->setRelation('member', $member);
            $need->setRelation('prices', collect());

            return $need;
        });
    }
}
