<?php

namespace App\Models;

use App\Enums\CashFlowTerms;
use App\Enums\CategorySort;
use App\Enums\ColorMode;
use App\Enums\Density;
use App\Models\Concerns\BelongsToUser;
use App\Services\GuidanceEvaluator;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per user, or none at all: User::settings() is a hasOne()->withDefault(),
 * so a user who has never opened Settings reads these $attributes defaults without
 * a row existing. Keep them in step with the migration's column defaults.
 */
class UserSetting extends Model
{
    use BelongsToUser;

    protected $fillable = ['landing_page', 'accounts_enabled', 'release_emails', 'bank_emails', 'digest_emails', 'cash_flow_terms', 'timezone', 'theme', 'density', 'category_sort', 'view_preferences'];

    protected $attributes = [
        'landing_page' => 'dashboard',
        'accounts_enabled' => true,
        // A column rather than a ViewPreference key: that registry is for how one
        // page draws itself, and an inbox preference is not a display toggle. See
        // the release-notes rule.
        'release_emails' => true,
        // The same kind of thing: whether a stopped bank feed is worth an email.
        'bank_emails' => true,
        // And whether the weekly digest may reach someone who has stopped signing in.
        'digest_emails' => true,
        'cash_flow_terms' => 'cash_in_out',
        // Null until the browser reports one: App\Support\UserClock reads that as
        // the app's own zone.
        'timezone' => null,
        'theme' => 'system',
        'density' => 'comfortable',
        'category_sort' => 'grouped',
        // Every per-view toggle defaults from App\Support\ViewPreference::KEYS, so
        // an untouched row stores nothing at all — see the view-preference rule.
        'view_preferences' => '{}',
    ];

    /**
     * Turning Accounts off has to hide account-gated guidance *now*, not in five
     * minutes' time.
     *
     * GuidanceRegistry::available() filters those rules out, but the answer is
     * cached per user, so a stale snapshot would keep drawing a nudge whose CTA
     * now 404s behind EnsureAccountsEnabled. This is the one write that changes
     * which rules exist, which is what earns it a hook where the general case
     * was deliberately rejected — see the guidance cache rule in docs/guidance-framework.md. It is
     * cheap here in a way it would not be on a domain model: this row is written
     * when somebody visits Settings, not once per autosaved grid cell.
     *
     * A changed timezone does too: it moves the month the rules are asked about.
     *
     * `wasRecentlyCreated` covers the first save, where wasChanged() is empty
     * because performInsert() never syncs changes.
     */
    protected static function booted(): void
    {
        static::saved(function (UserSetting $settings): void {
            if ($settings->wasRecentlyCreated || $settings->wasChanged(['accounts_enabled', 'timezone'])) {
                app(GuidanceEvaluator::class)->forgetById($settings->user_id);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'accounts_enabled' => 'boolean',
            'release_emails' => 'boolean',
            'bank_emails' => 'boolean',
            'digest_emails' => 'boolean',
            'cash_flow_terms' => CashFlowTerms::class,
            'theme' => ColorMode::class,
            'density' => Density::class,
            'category_sort' => CategorySort::class,
            'view_preferences' => 'array',
            'dashboard_seeded_at' => 'datetime',
            'dashboard_hint_dismissed_at' => 'datetime',
            'removed_widgets' => 'array',
            'tool_order' => 'array',
        ];
    }

    /** Whether this reader has ever taken a widget of this type off their dashboard. */
    public function hasRemovedWidget(string $type): bool
    {
        return in_array($type, $this->removed_widgets ?? [], true);
    }

    /** Never undone, by adding the widget again or by Restore defaults (the widget-suggestion rule). */
    public function recordRemovedWidget(string $type): void
    {
        if (! $this->hasRemovedWidget($type)) {
            $this->removed_widgets = [...$this->removed_widgets ?? [], $type];
            $this->save();
        }
    }

    /**
     * Route name for the chosen landing page, falling back to the dashboard when the
     * stored key no longer exists (a config edit) or names a page this user has turned
     * off — otherwise `/` would bounce into a 404.
     */
    public function landingRoute(): string
    {
        $page = config("finuoso.landing_pages.{$this->landing_page}");

        if ($page === null || (($page['requires_accounts'] ?? false) && ! $this->accounts_enabled)) {
            return 'dashboard';
        }

        return $page['route'];
    }
}
