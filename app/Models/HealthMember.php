<?php

namespace App\Models;

use App\Enums\HealthMemberRole;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person a comparison's plans would cover. Per comparison rather than per
 * user, because a household changes between enrollments — a newborn arrives, a
 * child ages off — and last year's comparison should still say who it was for.
 */
class HealthMember extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['comparison_id', 'name', 'role', 'sort_order'];

    /** A new person reads as an adult until somebody says otherwise; the migration's column default. */
    protected $attributes = ['role' => 'adult'];

    protected function casts(): array
    {
        return ['role' => HealthMemberRole::class, 'sort_order' => 'integer'];
    }

    /**
     * The reader's own row, which "Add your household" names "You". A name that
     * is a pronoun cannot take the forms a name takes ("You's employer", "You is
     * not on any plan"), so copy that puts the name in a sentence asks here.
     */
    public function isYou(): bool
    {
        return mb_strtolower(trim((string) $this->name)) === 'you';
    }

    /** The name inside a sentence: "all on you", "all on Dana". */
    public function inSentence(): string
    {
        return $this->isYou() ? 'you' : $this->name;
    }

    /** Before a noun: "your employer", "Dana's employer". Str::ucfirst() it to open a label. */
    public function possessive(): string
    {
        return $this->isYou() ? 'your' : "{$this->name}'s";
    }

    /** Standing alone: "as yours changes", "as Dana's changes". */
    public function possessiveAlone(): string
    {
        return $this->isYou() ? 'yours' : "{$this->name}'s";
    }

    public function comparison(): BelongsTo
    {
        return $this->belongsTo(HealthComparison::class, 'comparison_id');
    }

    public function scenarios(): HasMany
    {
        return $this->hasMany(HealthScenario::class, 'member_id')->orderBy('sort_order')->orderBy('id');
    }

    public function needs(): HasMany
    {
        return $this->hasMany(HealthCareNeed::class, 'member_id')->orderBy('sort_order')->orderBy('id');
    }
}
