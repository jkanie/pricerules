<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps the rows where 1 of the columns holds the text, ignoring the case of A to Z only, with % and _ taken as
 * written. SQLite's LOWER() folds A to Z only. PostgreSQL's LOWER() also folds É to é and other letters, while
 * strtolower() leaves the text's É as it is, so a search for "Éclair" did not find the name "Éclair" there.
 * TRANSLATE() folds A to Z only, so both databases keep the same rows.
 */
trait MatchesTextAtoZ
{
    /** @param  list<string>  $columns */
    protected static function whereHoldsText(Builder $query, array $columns, string $text): void
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($text)).'%';
        $fold = $query->getConnection()->getDriverName() === 'pgsql'
            ? "TRANSLATE(%s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')"
            : 'LOWER(%s)';
        $query->where(function (Builder $q) use ($columns, $fold, $like) {
            foreach ($columns as $column) {
                $q->orWhereRaw(sprintf($fold, $column)." LIKE ? ESCAPE '!'", [$like]);
            }
        });
    }
}
