<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** The few pieces of SQL that the databases write differently. */
final class Sql
{
    /**
     * Joins texts. On MariaDB "||" means "or", and quietly answers 0 or 1.
     *
     * @param  string  ...$parts  columns, or texts in single quotes; never what a person typed
     */
    public static function join(string ...$parts): string
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'concat('.implode(', ', $parts).')' : '('.implode(' || ', $parts).')';
    }

    /** What a person typed, safe inside LIKE ... ESCAPE '!'. MariaDB reads a backslash between quotes its own way. */
    public static function escapeLike(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }
}
