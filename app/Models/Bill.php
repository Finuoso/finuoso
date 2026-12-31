<?php

namespace App\Models;

use App\Bills\BillAgenda;
use App\Bills\BillMatcher;
use App\Bills\BillSchedule;
use App\Enums\BillDateStatus;
use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Models\Concerns\BelongsToUser;
use App\Support\MerchantNormalizer;
use App\Support\UserClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Something that comes round: rent, insurance, a streaming service.
 *
 * **An expectation, never a transaction** (the bill rule in
 * docs/bills-rules.md). No balance, worksheet total or report counts it, and
 * nothing here writes to the ledger.
 */
class Bill extends Model
{
    use BelongsToUser, HasFactory;

    /**
     * The dates that decide the schedule are left out on purpose, because each
     * has a writer that keeps the rest in step: `startFrom()`, `pause()`,
     * `end()` and `restart()`.
     */
    protected $fillable = ['name', 'amount', 'amount_varies', 'frequency', 'second_day', 'trial', 'remind_days', 'ends_on', 'category_id', 'account_id', 'note'];

    protected $attributes = ['direction' => 'out', 'amount_varies' => false, 'trial' => false];

    protected static function booted(): void
    {
        $forget = fn (Bill $bill) => app(BillMatcher::class)->forget((int) $bill->user_id);
        static::saved($forget);
        static::deleted($forget);
    }

    protected function casts(): array
    {
        return [
            'direction' => BillDirection::class,
            'amount' => 'decimal:2',
            'amount_varies' => 'boolean',
            'frequency' => BillFrequency::class,
            'anchor_on' => 'date',
            'second_day' => 'integer',
            'trial' => 'boolean',
            'remind_days' => 'integer',
            'active_from' => 'date',
            'ends_on' => 'date',
            'paused_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** Only the dates somebody answered or changed; the rest are worked out. */
    public function dates(): HasMany
    {
        return $this->hasMany(BillDate::class);
    }

    /** What a paycheck is made of; a bill has none. */
    public function lines(): HasMany
    {
        return $this->hasMany(BillLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Money going out. Every reader of bills asks through here; see BillDirection. */
    public function scopeOutgoing(Builder $query): Builder
    {
        return $query->where('direction', BillDirection::Out);
    }

    /** Paychecks. */
    public function scopeIncoming(Builder $query): Builder
    {
        return $query->where('direction', BillDirection::In);
    }

    public function isPaycheck(): bool
    {
        return $this->direction === BillDirection::In;
    }

    /** Pay before anything was taken out: a paycheck's positive lines. */
    public function gross(): float
    {
        return round((float) $this->lines->filter(fn (BillLine $line) => (float) $line->amount > 0)->sum('amount'), 2);
    }

    /**
     * The merchant a bank row would name: the one it was suggested from, or its
     * own name read the way a payee is. "Car insurance" typed by hand names none.
     */
    public function merchant(): string
    {
        return $this->merchant_key ?? mb_substr(MerchantNormalizer::key($this->name), 0, 191);
    }

    public function schedule(): BillSchedule
    {
        return new BillSchedule($this->anchor_on, $this->frequency, $this->ends_on, $this->second_day);
    }

    public function agenda(?Carbon $today = null): BillAgenda
    {
        return BillAgenda::for($this, $today ?? UserClock::today());
    }

    /** What a year of it costs at today's amount. A rate, so an end date does not shorten it. */
    public function annual(): float
    {
        return round((float) $this->amount * $this->frequency->perYear(), 2);
    }

    /**
     * Whether the next date is the end of a free trial. The anchor is the date the
     * trial was saved with, so it stops being one by itself once that has gone.
     */
    public function onTrial(BillAgenda $agenda): bool
    {
        return $this->trial && $agenda->next !== null && $agenda->next->scheduled->isSameDay($this->anchor_on);
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }

    /** Ended means it has an end date and no due date left before it. */
    public function hasEnded(?Carbon $today = null): bool
    {
        return $this->ends_on !== null && $this->agenda($today)->next === null;
    }

    /**
     * The date the edit form shows as next due. An ended bill answers with the
     * date that would come next, since clearing its end date brings it back.
     */
    public function nextDueOn(?Carbon $today = null): Carbon
    {
        $today ??= UserClock::today();

        return $this->agenda($today)->next?->on ?? $this->schedule()->withoutEnd()->onOrAfter($today);
    }

    /**
     * Restart the schedule from a due date the reader gave. Answers to dates
     * before it are history and stay. Anything stored from that day on, and any
     * change to a date still unanswered, described the old schedule and goes.
     *
     * Not saved here, so it can ride on the caller's own save.
     */
    public function startFrom(Carbon $day): self
    {
        $this->dates()
            ->where(fn (Builder $either) => $either
                ->where('due_on', '>=', $day)
                ->orWhere('status', BillDateStatus::Changed))
            ->delete();
        $this->unsetRelation('dates');

        return $this->forceFill(['anchor_on' => $day, 'active_from' => null]);
    }

    public function pause(): void
    {
        $this->forceFill(['paused_at' => $this->paused_at ?? now()])->save();
    }

    /**
     * Ended as of today: no due date is left, today's included. A date moved to
     * a later day goes with the rest, or the bill would still have a next one.
     */
    public function end(?Carbon $today = null): void
    {
        $this->dates()->where('status', BillDateStatus::Changed)->delete();
        $this->unsetRelation('dates');
        $this->forceFill([
            'paused_at' => null,
            'ends_on' => ($today ?? UserClock::today())->copy()->subDay(),
        ])->save();
    }

    /** Undoes a pause or an end. The dates that went by meanwhile are not asked about. */
    public function restart(?Carbon $today = null): void
    {
        $today ??= UserClock::today();

        $this->forceFill([
            'paused_at' => null,
            'ends_on' => $this->hasEnded($today) ? null : $this->ends_on,
            'active_from' => $today,
        ])->save();
    }
}
