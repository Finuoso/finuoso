<?php

namespace App\Mcp\Tools;

use App\Support\CurrentUser;
use App\Support\UnknownName;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * A read-only tool over one of Finuoso's engines: the shell every planning
 * tool shares, so the gate is written once (docs/mcp-rules.md, the scope rule).
 *
 * A tool is listed only while the token carries its SCOPE and, for a tool
 * over an optional one, while the user has that MODULE (or the ledger) on —
 * to a user with a tool off, it does not exist, the reason `module:` answers
 * 404. handle() asks the same question again, since a list is not a gate.
 *
 * The four annotations are fixed here rather than as attributes, which the
 * package reads off the concrete class only: every tool built on this is
 * read-only, idempotent and closed-world by construction.
 */
abstract class ReadTool extends Tool
{
    /** The `api.scopes` key the token must carry. */
    public const SCOPE = '';

    /** The module key the user must have on, or null for the core. */
    public const MODULE = null;

    /** Whether the tool reads the ledger, so is hidden while Accounts is off. */
    public const NEEDS_ACCOUNTS = false;

    /**
     * The figures, restated: an array matching outputSchema(). Services are
     * resolved here with app() rather than in a constructor, because the
     * package builds every tool on each `tools/list` and only one is called.
     *
     * @return array<string, mixed>
     */
    abstract public function answer(Request $request): array;

    /** @return array<string, mixed> */
    public function annotations(): array
    {
        return [
            'readOnlyHint' => true,
            'destructiveHint' => false,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ];
    }

    public function shouldRegister(Request $request): bool
    {
        return $this->refusal($request) === null;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (($refusal = $this->refusal($request)) !== null) {
            return Response::error($refusal);
        }

        try {
            return Response::structured($this->answer($request));
        } catch (UnknownName|ToolRefusal $e) {
            return Response::error($e->getMessage());
        }
    }

    /**
     * The scopes any one of which lists the tool. One for every tool but
     * `explain_figure`, whose keys span areas and which checks the key's own
     * scope again when it is called.
     *
     * @return list<string>
     */
    public static function scopes(): array
    {
        return [static::SCOPE];
    }

    /** Why this connection may not use the tool, or null when it may. */
    protected function refusal(Request $request): ?string
    {
        $user = $request->user();
        if ($user === null || ! collect(static::scopes())->contains(fn (string $scope) => $user->tokenCan($scope))) {
            return 'This connection was not granted the '.implode(' or ', static::scopes()).' scope.';
        }
        if (static::MODULE !== null && ! CurrentUser::moduleEnabled(static::MODULE)) {
            return 'The user has not turned this tool on in Finuoso.';
        }
        if (static::NEEDS_ACCOUNTS && ! CurrentUser::accountsEnabled()) {
            return 'The user has turned Accounts off in Finuoso.';
        }

        return null;
    }
}
