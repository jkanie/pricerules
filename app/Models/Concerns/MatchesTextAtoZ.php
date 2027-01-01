<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps the rows where 1 of the columns holds the text, ignoring the case of A to Z only, with % and _ taken as
 * written. SQLite's LOWER() folds A to Z only. PostgreSQL's LOWER() also folds É to é and other letters, while
 * strtolower() leaves the text's É as it is, so a search for "Éclair" did not find the name "Éclair" there.
 * TRANSLATE() folds A to Z only, so both databases keep the same rows. orderByText() gives both the same order.
 */
trait MatchesTextAtoZ
{
    /** @param  list<string>  $columns */
    protected static function whereHoldsText(Builder $query, array $columns, string $text): void
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($text)).'%';
        $fold = self::isPostgres($query)
            ? "TRANSLATE(%s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')"
            : 'LOWER(%s)';
        $query->where(function (Builder $q) use ($columns, $fold, $like) {
            foreach ($columns as $column) {
                $q->orWhereRaw(sprintf($fold, $column)." LIKE ? ESCAPE '!'", [$like]);
            }
        });
    }

    /**
     * Orders by a text column in code point order, with A to Z folded when $foldCase is set. SQLite compares the
     * bytes. PostgreSQL compares by the database's collation (the postgres Docker image makes its database in
     * en_US.utf8), and an en-US collation passes over hyphens at first: in an ICU en-US database, A-2 came after A1,
     * where SQLite puts it before. COLLATE "C" compares the bytes, as SQLite does.
     */
    protected static function orderByText(Builder $query, string $column, string $direction, bool $foldCase = false): void
    {
        if (self::isPostgres($query)) {
            $expression = $foldCase
                ? "TRANSLATE($column, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')"
                : $column;
            $query->orderByRaw($expression.' COLLATE "C" '.($direction === 'desc' ? 'desc' : 'asc'));
        } else {
            $query->orderByRaw(($foldCase ? "LOWER($column)" : $column).' '.($direction === 'desc' ? 'desc' : 'asc'));
        }
    }

    private static function isPostgres(Builder $query): bool
    {
        return $query->getConnection()->getDriverName() === 'pgsql';
    }
}
