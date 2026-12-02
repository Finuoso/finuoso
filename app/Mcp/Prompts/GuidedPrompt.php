<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;

/**
 * A guided session the user starts from their assistant: a fixed walk through
 * tools this server already has, in an order that answers one recurring
 * question (docs/mcp-rules.md, the prompts rule).
 *
 * A prompt is the one thing on this server that speaks to the model, and it may
 * because the user chose it: tools describe themselves and never steer, while a
 * prompt is the user's own request in Finuoso's words. It adds no figure and no
 * arithmetic — every number in the conversation still comes from a tool.
 *
 * **It names only tools this connection can call.** Listed only while the token
 * holds every scope in SCOPES; a step over a further area is written in only
 * while that scope is held too, so the model is never told to call a tool it
 * was not given. The package's `prompts/get` resolves through the same
 * shouldRegister() filter, so a prompt that is not listed cannot be fetched.
 */
abstract class GuidedPrompt extends Prompt
{
    /** @var list<string> the scopes the prompt's required steps read */
    public const SCOPES = [];

    /** Said at the end of every prompt: where the figures come from and what they are not. */
    private const CLOSING = <<<'TEXT'
        Use only the figures these tools return, and say which tool each came from. Where a
        tool has nothing for a step, say that Finuoso has nothing there rather than
        estimating it. These are calculations from my own figures and assumptions, not
        financial advice, so do not recommend financial products.
        TEXT;

    /** The steps, in order, as Markdown; each names the tool it calls in backticks. */
    abstract protected function steps(Request $request): string;

    public function shouldRegister(Request $request): bool
    {
        return collect(static::SCOPES)->every(fn (string $scope) => $this->holds($request, $scope));
    }

    public function handle(Request $request): Response
    {
        return Response::text(trim($this->steps($request))."\n\n".preg_replace('/\s+/', ' ', self::CLOSING));
    }

    protected function holds(Request $request, string $scope): bool
    {
        return (bool) $request->user()?->tokenCan($scope);
    }
}
