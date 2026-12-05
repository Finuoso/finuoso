<?php

namespace App\Console\Commands;

use App\Services\ConnectedApps;
use Illuminate\Console\Command;

/**
 * Remove the assistant clients a sign-in attempt registered and nothing ever
 * used (docs/mcp-rules.md, "Registration is anonymous"). Scheduled hourly while
 * the MCP server is on; ConnectedApps::pruneAbandonedAssistants() is the rule.
 */
class PruneAssistantClients extends Command
{
    /**
     * How old an unused registration must be before it goes. An hour is far
     * past any sign-in still in progress, whose code lives ten minutes. It is
     * short, and the run hourly, because unclaimed rows are what the
     * registration ceiling counts (`mcp.unclaimed_clients`): at a day, one
     * address within its own hourly allowance could fill the ceiling alone and
     * stop everyone connecting until the next morning. At an hour it holds at
     * most two hours' worth.
     */
    private const GRACE_HOURS = 1;

    protected $signature = 'finuoso:prune-assistant-clients';

    protected $description = 'Delete self-registered assistant clients that hold no connection';

    public function handle(ConnectedApps $apps): int
    {
        $count = $apps->pruneAbandonedAssistants(now()->subHours(self::GRACE_HOURS));

        $this->info("Removed {$count} unused assistant ".($count === 1 ? 'client' : 'clients').'.');

        return self::SUCCESS;
    }
}
