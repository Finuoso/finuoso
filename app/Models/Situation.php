<?php

namespace App\Models;

use App\Enums\Employment;
use App\Enums\FilingStatus;
use App\Enums\IncomePattern;
use App\Models\Concerns\BelongsToUser;
use App\Support\UserClock;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * What is true of the person rather than of any one tool: one row per user, or
 * none until they say something. Read it through current(), which answers an
 * unsaved, all-null row for a user who has said nothing.
 *
 * **Null is "never said", never "no".** Every reader keeps the two apart, and a
 * tool that meets a null behaves exactly as it did before this table existed.
 * See docs/situation-rules.md.
 */
class Situation extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'birth_date', 'has_partner', 'child_birth_years', 'employment', 'income_pattern',
        'filing_status', 'federal_rate_pct', 'state_rate_pct', 'declined',
    ];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'has_partner' => 'boolean',
            'child_birth_years' => 'array',
            'employment' => Employment::class,
            'income_pattern' => IncomePattern::class,
            'filing_status' => FilingStatus::class,
            'federal_rate_pct' => 'decimal:2',
            'state_rate_pct' => 'decimal:2',
            'declined' => 'array',
        ];
    }

    public static function current(): self
    {
        return self::forUser()->first() ?? new self;
    }

    /**
     * Keep an answer given inside a tool, where the profile has none. Only ever
     * fills a blank: a tool's own copy can differ for a good reason (last year's
     * tax bracket on last year's comparison), and must not rewrite the profile.
     *
     * @param  array<string, mixed>  $facts
     */
    public static function rememberIfBlank(array $facts): void
    {
        $situation = self::current();
        $new = array_filter($facts, fn ($value, $key) => $value !== null && $situation->{$key} === null, ARRAY_FILTER_USE_BOTH);

        if ($new !== []) {
            $situation->fill($new)->save();
        }
    }

    /**
     * The one answer to "when were they born?". The retirement plan's copy wins
     * while there is a plan, since every projection reads that one (the
     * birth-date rule).
     */
    public function birthDate(?RetirementPlan $plan = null): ?CarbonInterface
    {
        $plan ??= RetirementPlan::forUser()->first();

        return $plan?->birth_date ?? $this->birth_date;
    }

    /** Whether they reach an age by the last day of a year, or null while unknown. */
    public function reachesAgeBy(int $age, int $year): ?bool
    {
        $born = $this->birthDate();

        return $born === null ? null : $born->year + $age <= $year;
    }

    /** Filing as married says there is a partner, so that answer is not asked for twice. */
    public function hasPartner(): ?bool
    {
        return $this->has_partner ?? ($this->filing_status?->isMarried() ? true : null);
    }

    /**
     * Birth years of the children who are still under an age at the end of a
     * year, oldest first. Empty both for "none" and for "never said"; ask
     * child_birth_years itself when the difference matters.
     *
     * @return list<int>
     */
    public function childrenUnder(int $age, ?int $year = null): array
    {
        $year ??= UserClock::today()->year;
        $years = array_filter(
            array_map('intval', $this->child_birth_years ?? []),
            fn (int $born) => $year - $born < $age,
        );
        sort($years);

        return $years;
    }

    /**
     * Those children as people a picker or a household can list: "Child born
     * 2015", with a second one of the same year told apart. No names are kept
     * here, so a tool that wants one lets the reader type over this.
     *
     * @return list<string>
     */
    public function childLabels(int $under = PHP_INT_MAX, ?int $year = null): array
    {
        $seen = [];

        return array_map(function (int $born) use (&$seen) {
            $seen[$born] = ($seen[$born] ?? 0) + 1;

            return 'Child born '.$born.($seen[$born] > 1 ? ' ('.$seen[$born].')' : '');
        }, $this->childrenUnder($under, $year));
    }
}
