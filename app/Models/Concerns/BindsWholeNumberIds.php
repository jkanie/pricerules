<?php

namespace App\Models\Concerns;

/**
 * Finds a model for a route such as /api/orders/{order} only when the value is a whole number of 1 or more that fits
 * in a bigint. PostgreSQL refuses to compare the bigint id with text such as "abc", or with a number past bigint,
 * which gave 500. SQLite answered 404 for the same requests, and now both do.
 */
trait BindsWholeNumberIds
{
    public function resolveRouteBinding($value, $field = null)
    {
        if ($field !== null) {
            return parent::resolveRouteBinding($value, $field);
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : parent::resolveRouteBinding($id, $field);
    }
}
