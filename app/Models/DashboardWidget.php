<?php

namespace App\Models;

use App\Dashboard\WidgetRegistry;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DashboardWidget extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['type', 'settings', 'sort_order'];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    /**
     * Lay out WidgetRegistry::DEFAULTS for the signed-in user, at the head of the
     * order. The dashboard's first visit and Restore defaults both come here; the
     * caller owns the transaction.
     */
    public static function seedDefaults(): void
    {
        foreach (WidgetRegistry::DEFAULTS as $i => $type) {
            self::create(['type' => $type, 'sort_order' => $i]);
        }
    }

    /**
     * Put a widget after everything already on the signed-in user's dashboard. The
     * one way a widget is added, by the picker or by a suggestion.
     *
     * @param  array<string, mixed>|null  $settings
     */
    public static function place(string $type, ?array $settings = null): self
    {
        return self::create([
            'type' => $type,
            'settings' => $settings,
            'sort_order' => (int) (self::forUser()->max('sort_order') ?? -1) + 1,
        ]);
    }

    public function setting(string $key): mixed
    {
        return $this->settings[$key] ?? null;
    }
}
