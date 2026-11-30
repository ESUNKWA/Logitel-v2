<?php

namespace App\Support;

/**
 * The modules this installation was sold (config/modules.php, set in the environment by Ekwatech).
 * One place to ask, so every screen agrees.
 */
final class Modules
{
    /** « Gestion + Site »: the public website, its content menus and the online booking requests. */
    public static function website(): bool
    {
        return (bool) config('modules.website', true);
    }
}
