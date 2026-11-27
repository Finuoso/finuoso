<?php

namespace App\Support;

class NumericInput
{
    /**
     * Strip formatting characters ($, commas, %, spaces, parentheses for negatives)
     * that users commonly paste into money/percentage fields, so "numeric" validation
     * rules see a plain number. Leaves already-numeric or non-string values untouched.
     */
    public static function sanitize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || is_numeric($trimmed)) {
            return $value;
        }

        $negative = str_starts_with($trimmed, '(') && str_ends_with($trimmed, ')');
        $cleaned = str_replace(['$', ',', '%', ' ', '(', ')'], '', $trimmed);

        if ($cleaned === '' || ! is_numeric($cleaned)) {
            return $value;
        }

        return $negative ? '-'.ltrim($cleaned, '-') : $cleaned;
    }

    /**
     * Sanitize a set of fields on a request payload array, leaving absent keys untouched.
     *
     * @param  array<int, string>  $fields
     */
    public static function sanitizeFields(array $data, array $fields): array
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = self::sanitize($data[$field]);
            }
        }

        return $data;
    }
}
