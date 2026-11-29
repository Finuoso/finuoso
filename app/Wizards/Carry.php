<?php

namespace App\Wizards;

/**
 * A flow's state as hidden fields: a nested array of scalars flattened into
 * `name[a][b] => value` pairs for `wizards/_carry`.
 *
 * Posted hidden fields are the whole of a wizard's state — no session key, no
 * draft table — which is what makes Back free and an abandoned flow leave
 * nothing behind (docs/wizard-rules.md). Keys are preserved, so a row posted
 * as `rows[7]` comes back as `rows[7]`. Values must already be scalars or null:
 * a flow turns its enums and booleans into what a form can carry before calling
 * this, since only it knows which way round they go.
 */
final class Carry
{
    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, string>
     */
    public static function fields(string $name, array $data): array
    {
        $fields = [];

        foreach ($data as $key => $value) {
            $field = "{$name}[{$key}]";

            if (is_array($value)) {
                $fields += self::fields($field, $value);
            } else {
                $fields[$field] = $value === null ? '' : (string) $value;
            }
        }

        return $fields;
    }
}
