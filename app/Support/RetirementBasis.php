<?php

namespace App\Support;

/**
 * Reading a piecewise basis: which piece a contribution falls in, and the
 * contribution that makes the money last, solved piece by piece.
 *
 * RetirementProjector::basis() is affine in the contribution C only between
 * the contributions at which an employer match reaches its cap, so it ships
 * one (a, b) pair per piece (the match rule in docs/retirement-rules.md).
 * Every reader on the server comes through here; retirement-chart.js has the
 * browser's twin, pieceAt() and requiredContribution(), and the two move
 * together the way the two compose() functions do.
 */
final class RetirementBasis
{
    /**
     * The basis with a/b/a_at_retirement/b_at_retirement swapped for the piece
     * $contribution sits in. A basis with one piece is returned as it is.
     *
     * @param  array<string, mixed>  $basis
     * @return array<string, mixed>
     */
    public static function at(array $basis, float $contribution): array
    {
        if (empty($basis['pieces'])) {
            return $basis;
        }

        $chosen = $basis['pieces'][0];

        foreach ($basis['pieces'] as $piece) {
            if ($contribution >= $piece['from']) {
                $chosen = $piece;
            }
        }

        unset($chosen['from']);

        return array_replace($basis, $chosen);
    }

    /**
     * The monthly contribution at which the ending balance lands on zero, or
     * null when no contribution moves it (b[T] = 0: past the retirement date).
     *
     * The ending balance only rises with C, the match included, and is
     * continuous across the pieces, so the first piece whose own root falls
     * before the next piece starts holds the answer. Within that piece it is
     * the old closed form, (W·d[T] − a[T]) ÷ b[T], floored at where the piece
     * starts, which for the first piece is the old floor at zero.
     *
     * @param  array<string, mixed>  $basis
     */
    public static function requiredContribution(array $basis, float $annualSpend): ?float
    {
        $pieces = empty($basis['pieces'])
            ? [['from' => 0.0, 'a' => $basis['a'], 'b' => $basis['b']]]
            : $basis['pieces'];

        $last = count($basis['a']) - 1;
        $need = $annualSpend * $basis['d'][$last];

        if ($pieces[0]['b'][$last] <= 0) {
            return null;
        }

        foreach ($pieces as $p => $piece) {
            $b = $piece['b'][$last];

            if ($b <= 0) {
                continue;
            }

            $root = ($need - $piece['a'][$last]) / $b;
            $next = $pieces[$p + 1]['from'] ?? INF;

            if ($root < $next) {
                return max((float) $piece['from'], $root);
            }
        }

        return null;
    }
}
