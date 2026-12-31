<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Services\BudgetByMonth;
use App\Services\BudgetSummaryService;
use App\Support\CurrentUser;
use App\Support\UserClock;
use Illuminate\Validation\Rule;

class CategorySpotlightWidget extends WidgetType
{
    public function __construct(private BudgetSummaryService $summary, private BudgetByMonth $byMonth) {}

    public function key(): string
    {
        return 'category-spotlight';
    }

    public function label(): string
    {
        return 'Category Spotlight';
    }

    public function description(): string
    {
        return 'One category up close: year-to-date actual vs its prorated budget.';
    }

    public function settingsRules(): array
    {
        return ['settings.category_id' => [
            'required', 'integer',
            Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
        ]];
    }

    public function configField(): ?string
    {
        return 'category_id';
    }

    public function configOptions(): array
    {
        return Category::forUser()->orderBy('group_name')->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Category $category) => [$category->id => $category->group_name.' — '.$category->name])
            ->all();
    }

    public function title(DashboardWidget $widget): string
    {
        $category = $this->category($widget);

        return $category ? 'Category: '.$category->name : $this->label();
    }

    public function data(DashboardWidget $widget): array
    {
        $category = $this->category($widget);

        if (! $category) {
            return ['missing' => true];
        }

        $year = (int) UserClock::today()->year;
        // The Tracking to Budget widget's measure, so the two agree: over the
        // months that carry tracking (BudgetSummaryService::overMonths()).
        $months = $this->summary->trackedMonths($year);

        return [
            'missing' => false,
            'category' => $category,
            'year' => $year,
            'tracked_months' => count($months),
            'row' => $this->summary->overMonths($this->summary->ytdComparison($year), $this->byMonth->forYear($year), $months)
                ->firstWhere('category_id', $category->id),
        ];
    }

    private function category(DashboardWidget $widget): ?Category
    {
        return Category::forUser()->find((int) $widget->setting('category_id'));
    }
}
