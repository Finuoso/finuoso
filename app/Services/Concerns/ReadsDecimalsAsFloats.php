<?php

namespace App\Services\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * For the services that run the health calculator hundreds of times a
 * request — the break-even curve and the simulation.
 */
trait ReadsDecimalsAsFloats
{
    /**
     * A copy whose money and rate columns read as plain floats. A `decimal:2`
     * cast formats through arbitrary-precision arithmetic on every read — about
     * twenty microseconds, twenty-odd times per estimate. The values are the
     * same: the calculator casts every one of them to float as it reads it. A
     * copy also means a caller can set a need's count without touching the
     * comparison's.
     *
     * @template T of Model
     *
     * @param  T  $model
     * @return T
     */
    private function readFast(Model $model): Model
    {
        $copy = clone $model;
        $copy->mergeCasts(array_map(
            fn (string $cast) => 'float',
            array_filter($copy->getCasts(), fn (string $cast) => str_starts_with($cast, 'decimal')),
        ));

        return $copy;
    }
}
