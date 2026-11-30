<?php

namespace App\Support;

use RuntimeException;

/**
 * An account or category asked for by a name the user has none of, with the
 * names they do have, so the answer can say what would have matched.
 * Thrown by TransactionLookup.
 */
final class UnknownName extends RuntimeException
{
    /** @param  list<string>  $known */
    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly array $known,
    ) {
        $list = $known === [] ? "The user has no {$kind}s." : "The user's {$kind}s are: ".implode(', ', $known).'.';

        parent::__construct("No {$kind} is named \"{$name}\". {$list}");
    }
}
