<?php

namespace App\Mcp\Tools;

use App\Support\CurrentUser;
use App\Support\TransactionLookup;
use App\Support\UnknownName;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * The bounded transaction lookup (App\Support\TransactionLookup), the one tool
 * that hands an assistant ledger rows rather than a computed figure. ROADMAP
 * "LLM access" records why it is allowed and why it is capped.
 *
 * Needs `read:ledger`, the scope the phone's ledger routes name. Hidden as well
 * while the user has Accounts off: to that user the ledger does not exist, the
 * reason EnsureAccountsEnabled answers 404 rather than 403.
 *
 * Payee and memo are text from bank files and feeds, written by strangers, so
 * the output schema says where they come from. The description states only
 * what the tool does (docs/mcp-rules.md, the scope rule's last sentence).
 */
#[IsReadOnly]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class FindTransactions extends Tool
{
    public const SCOPE = 'read:ledger';

    protected string $name = 'find_transactions';

    protected string $title = 'Find transactions';

    protected string $description = <<<'MARKDOWN'
        Searches the user's account ledger in Finuoso and returns the matching
        transactions, newest first: at most `limit` of them (20 by default, 50 at most),
        with the number that matched in all. Every filter is optional and they combine:
        an account or category by name, text contained in the payee or memo, a date
        range, an amount range compared without sign, and whether money came in or went
        out. Amounts are signed decimal strings in the user's currency; negative is
        money out.
    MARKDOWN;

    public function shouldRegister(Request $request): bool
    {
        return (bool) $request->user()?->tokenCan(self::SCOPE) && CurrentUser::accountsEnabled();
    }

    public function handle(Request $request, TransactionLookup $lookup): Response|ResponseFactory
    {
        if (! $request->user()?->tokenCan(self::SCOPE)) {
            return Response::error('This connection was not granted the read:ledger scope.');
        }
        if (! CurrentUser::accountsEnabled()) {
            return Response::error('The user has turned Accounts off in Finuoso, so there is no ledger to search.');
        }

        $criteria = $request->validate(TransactionLookup::rules());

        try {
            return Response::structured($lookup->find($criteria));
        } catch (UnknownName $e) {
            return Response::error($e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'account' => $schema->string()->description('An account name, matched exactly but ignoring case. Omit to search every account.'),
            'category' => $schema->string()->description('A category name, matched exactly but ignoring case. A split transaction matches when one of its lines has the category.'),
            'text' => $schema->string()->description('Text the payee or the memo contains, ignoring case.'),
            'from' => $schema->string()->format('date')->description('Earliest date, inclusive (YYYY-MM-DD).'),
            'to' => $schema->string()->format('date')->description('Latest date, inclusive (YYYY-MM-DD).'),
            'amount_min' => $schema->number()->min(0)->description('Smallest amount, compared without sign.'),
            'amount_max' => $schema->number()->min(0)->description('Largest amount, compared without sign.'),
            'direction' => $schema->string()->enum(['in', 'out'])->description('"out" for money leaving the account, "in" for money arriving.'),
            'limit' => $schema->integer()->min(1)->max(TransactionLookup::MAX_LIMIT)->description('How many transactions to return; 20 when omitted.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'matching' => $schema->integer()->description('How many transactions matched the filters in all.')->required(),
            'returned' => $schema->integer()->description('How many are listed here: the matches, newest first, up to the limit.')->required(),
            'transactions' => $schema->array()->items($schema->object([
                'id' => $schema->integer(),
                'date' => $schema->string(),
                'account' => $schema->string(),
                'amount' => $schema->string()->description('Signed: negative is money out.'),
                'payee' => $schema->string()->description('As written in the bank file or feed, or typed by the user.'),
                'memo' => $schema->string()->nullable()->description('As written in the bank file or feed, or typed by the user.'),
                'category' => $schema->string()->nullable()->description('Null when uncategorized or split.'),
                'splits' => $schema->array()->items($schema->object([
                    'category' => $schema->string()->nullable(),
                    'amount' => $schema->string(),
                ]))->description('The lines of a split transaction; empty otherwise. Negative lines on a deposit are deductions taken out of a paycheck.'),
                'status' => $schema->string()->description('cleared, uncleared or pending.'),
                'transfer' => $schema->boolean()->description('True when the transaction is one leg of a transfer between the user\'s own accounts.'),
            ]))->required(),
        ];
    }
}
