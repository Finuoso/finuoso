<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\FinancialSnapshot;
use App\Mcp\Tools\FindTransactions;
use App\Mcp\Tools\FollowUpsTool;
use App\Mcp\Tools\NextStepsTool;
use App\Mcp\Tools\SavingsGoalsTool;
use App\Mcp\Tools\RetirementOutlookTool;
use App\Mcp\Tools\RetirementOutlookAtTool;
use App\Mcp\Tools\DebtOverviewTool;
use App\Mcp\Tools\DebtPayoffAtTool;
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

    protected string $version = '0.4.0-dev';

    protected string $instructions = <<<'MARKDOWN'
        Finuoso is the user's own budgeting and financial-planning app. Its tools return
        figures Finuoso has already calculated from what the user entered or imported:
        budgets, savings goals, debts, retirement and insurance plans. Amounts are decimal
        strings. The tools are read-only; Finuoso cannot move money.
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
    ];

    protected array $resources = [];

    protected array $prompts = [];
}
