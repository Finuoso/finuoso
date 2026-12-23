<?php

namespace App\Models;

use App\Enums\AssetKind;
use App\Models\Concerns\BelongsToUser;
use App\Support\CurrentUser;
use App\Support\UserClock;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;

/**
 * A home, a vehicle, anything else a household owns that is not an account.
 *
 * **It feeds net worth and nothing else.** A house is not money anyone can pay
 * a debt with, so no capacity tier, savings figure, goal target or retirement
 * pot reads this table — `AssetTest::test_only_the_known_surfaces_read_assets`
 * holds that. See the net-worth-only rule in docs/asset-rules.md.
 */
class Asset extends Model
{
    use BelongsToUser, HasFactory;

    /**
     * `valued_on` is deliberately absent: it is written by the hook below and
     * by the balance review's confirmation, never taken from a request.
     */
    protected $fillable = ['name', 'kind', 'value'];

    /**
     * `valued_on` follows the figure: set on create, and moved to today
     * whenever the value changes. A rename or a change of kind leaves it
     * alone, which is the whole reason this is not `updated_at`. A writer that
     * sets it explicitly (the balance review, a factory) is left alone too.
     */
    protected static function booted(): void
    {
        static::saving(function (Asset $asset) {
            if (! $asset->exists) {
                $asset->valued_on ??= UserClock::today()->toDateString();
            } elseif ($asset->isDirty('value') && ! $asset->isDirty('valued_on')) {
                $asset->valued_on = UserClock::today()->toDateString();
            }
        });
    }

    /**
     * The rules for one asset's fields, shared by the assets page and the debt
     * modal's "a new one" choice, so the two doors cannot disagree about what
     * an asset is. `$prefix` names the fields as the debt modal posts them.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(?Asset $ignore = null, string $prefix = ''): array
    {
        return [
            $prefix.'name' => [
                'required', 'string', 'max:60',
                Rule::unique('assets', 'name')->where('user_id', CurrentUser::id())->ignore($ignore?->id),
            ],
            $prefix.'kind' => ['required', Rule::enum(AssetKind::class)],
            $prefix.'value' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ];
    }

    protected function casts(): array
    {
        return [
            'kind' => AssetKind::class,
            'value' => 'decimal:2',
            'valued_on' => 'date',
        ];
    }

    /**
     * The loans that paid for it, open or closed. A closed one is kept: it is
     * the record that this asset was bought on credit and is now paid off.
     */
    public function debts(): HasMany
    {
        return $this->hasMany(DebtAccount::class);
    }

    /** What the household's assets are worth together, as one figure. */
    public static function totalForUser(): float
    {
        return round((float) static::forUser()->sum('value'), 2);
    }
}
