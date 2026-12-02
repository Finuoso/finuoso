<?php

namespace App\Mcp\Servers;

use App\Mcp\Prompts\DebtCheckInPrompt;
use App\Mcp\Prompts\MonthlyReviewPrompt;
use App\Mcp\Prompts\PlanNextYearPrompt;
use App\Mcp\Tools\AnalyzeOfferTool;
use App\Mcp\Tools\BudgetSummaryTool;
use App\Mcp\Tools\CategoryDetailTool;
use App\Mcp\Tools\DebtOverviewTool;
use App\Mcp\Tools\DebtPayoffAtTool;
use App\Mcp\Tools\ExplainFigureTool;
use App\Mcp\Tools\FinancialSnapshot;
use App\Mcp\Tools\FindTransactions;
use App\Mcp\Tools\FollowUpsTool;
use App\Mcp\Tools\GivingPlanTool;
use App\Mcp\Tools\HealthPlanCostsTool;
use App\Mcp\Tools\LifeInsuranceNeedTool;
use App\Mcp\Tools\MonthInReviewTool;
use App\Mcp\Tools\NextStepsTool;
use App\Mcp\Tools\NextYearPlanTool;
use App\Mcp\Tools\PaymentCapacityTool;
use App\Mcp\Tools\PlanAccuracyTool;
use App\Mcp\Tools\RetirementOutlookAtTool;
use App\Mcp\Tools\RetirementOutlookTool;
use App\Mcp\Tools\SavingsGoalsTool;
use App\Mcp\Tools\SeasonalityTool;
use App\Mcp\Tools\WhereToFocusTool;
use App\Mcp\Tools\YearEndForecastTool;
use Laravel\Mcp\Server;

/**
 * The MCP server at `/mcp`: what an assistant the user connected may ask
 * Finuoso. Read-only, and tools wrap the engines' value objects rather than
 * raw rows (ROADMAP "LLM access"). Each tool names the scope it needs.
 *
 * The instructions are a statement of what the server is, not directions to
 * the model: both assistant vendors refuse connectors whose text steers the
 * model, and the figures here are calculations, not advice.
 */
class FinuosoServer extends Server
{
    protected string $name = 'Finuoso';

    /** Replaced in boot() by the running version, so a client sees what it talks to. */
    protected string $version = '0.0.0';

    protected string $instructions = <<<'MARKDOWN'
        Finuoso is the user's own budgeting and financial-planning app. Its tools return
        figures Finuoso has already calculated from what the user entered or imported:
        budgets, savings goals, debts, retirement and insurance plans. Amounts are decimal
        strings. The tools are read-only; Finuoso cannot move money. Which tools and
        prompts are listed depend on what the user granted this connection and on the
        features they have turned on in Finuoso. Projections are calculations from the user's own
        figures and stated assumptions, not financial advice.
    MARKDOWN;

    protected array $tools = [
        FinancialSnapshot::class,
        FindTransactions::class,
        NextStepsTool::class,
        FollowUpsTool::class,
        SavingsGoalsTool::class,
        RetirementOutlookTool::class,
        RetirementOutlookAtTool::class,
        DebtOverviewTool::class,
        DebtPayoffAtTool::class,
        PaymentCapacityTool::class,
        AnalyzeOfferTool::class,
        BudgetSummaryTool::class,
        WhereToFocusTool::class,
        MonthInReviewTool::class,
        YearEndForecastTool::class,
        PlanAccuracyTool::class,
        SeasonalityTool::class,
        NextYearPlanTool::class,
        CategoryDetailTool::class,
        LifeInsuranceNeedTool::class,
        HealthPlanCostsTool::class,
        GivingPlanTool::class,
        ExplainFigureTool::class,
    ];

    /**
     * Every tool on one `tools/list` page. The package pages at 15, and past
     * that a client that does not follow `nextCursor` would silently never see
     * the later tools; the whole list is a few kilobytes.
     */
    public int $defaultPaginationLength = 50;

    protected array $resources = [];

    protected function boot(): void
    {
        $this->version = (string) config('finuoso.about.version');
    }

    /**
     * Guided sessions the user starts (GuidedPrompt), each listed only while
     * the connection can call every tool it names.
     */
    protected array $prompts = [
        MonthlyReviewPrompt::class,
        PlanNextYearPrompt::class,
        DebtCheckInPrompt::class,
    ];
}
