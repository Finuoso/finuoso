<?php

namespace App\Support;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * An account or category asked for by a name the user has none of, with the
 * names they do have, so the answer can say what would have matched.
 * Thrown by TransactionLookup and the MCP tools that take a name.
 */
final class UnknownName extends RuntimeException
{
    /** @param  list<string>  $known */
    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly array $known,
    ) {
        $plural = Str::plural($kind);
        $list = $known === [] ? "The user has no {$plural}." : "The user's {$plural} are: ".implode(', ', $known).'.';

        parent::__construct("No {$kind} is named \"{$name}\". {$list}");
    }
}
