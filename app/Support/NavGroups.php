<?php

namespace App\Support;

use App\Enums\Department;
use App\Models\CatalogItem;
use App\Models\User;

/**
 * The folding menu groups (client request, 2026-11-24): « Site web », « Configuration » and
 * « Personnel » (2026-12-10: staff accounts, roles and the activity log taken out of Configuration)
 * in the « Plus » menu (mode simple) and the sidebar (mode complet). Route patterns of each group's pages:
 * the group of the current page starts open. One list for both layouts.
 */
final class NavGroups
{
    /** @var list<string> */
    public const SITE = ['admin.site.*'];

    /** @var list<string> */
    public const CONFIGURATION = [
        'admin.hotel.*',
        'admin.modules.*',
        'admin.room-types.*',
        'admin.special-rates.*',
        'admin.perks.*',
        'admin.taxes.*',
        'admin.settings.*',
        'admin.catalog.*',
        'admin.venues.*',
    ];

    /** @var list<string> */
    public const STAFF = [
        'admin.users.*',
        'admin.roles.*',
        'admin.activity.*',
    ];

    /** Permissions that show the « Personnel » group (each one shows its own link). */
    public const STAFF_PERMISSIONS = ['users.manage', 'roles.manage', 'activity.view'];

    /**
     * Sales services in the menu for `$user`: those she may sell for, once they have an active
     * catalogue item — or all of them for whoever manages the catalogue (to set them up).
     *
     * @return list<Department>
     */
    public static function saleServices(?User $user): array
    {
        if (! $user?->can('sales.create')) {
            return [];
        }
        $manager = $user->can('catalog.manage');
        $active = $manager ? [] : CatalogItem::query()->active()->distinct()->pluck('department')
            ->map(fn ($d) => $d instanceof Department ? $d->value : (string) $d)->all();

        return array_values(array_filter(Department::offeredCounterServices(), fn ($d) => $manager || in_array($d->value, $active, true)));
    }
}
