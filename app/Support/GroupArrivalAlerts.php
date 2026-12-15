<?php

namespace App\Support;

use App\Models\Reservation;
use Illuminate\Support\Collection;

/**
 * Group bookings, step 3 (client request, 2026-12-16): the employees expected but not arrived yet
 * (Reservation::scopeLateGroupArrivals()), grouped by group booking — for the silent alert of the
 * layout, the home / dashboard indicator and the groups list. Company, reference, how many and
 * since when only: never an amount nor an employee's name.
 */
final class GroupArrivalAlerts
{
    /**
     * @return Collection<int, array{id: int, reference: string, company: string, late: int, since: string, rooms: list<int>, url: string}>
     */
    public static function groups(): Collection
    {
        return Reservation::query()
            ->lateGroupArrivals()
            ->with(['group.guest'])
            ->orderBy('check_in')
            ->get()
            ->groupBy('reservation_group_id')
            ->map(fn (Collection $rooms) => [
                'id' => (int) $rooms->first()->reservation_group_id,
                'reference' => $rooms->first()->group->reference(),
                'company' => (string) $rooms->first()->group->guest?->fullName(),
                'late' => $rooms->count(),
                'since' => $rooms->first()->check_in->format('d/m à H\hi'),
                // Ids of the late rooms: « Masquer » hides the card until another room becomes late.
                'rooms' => $rooms->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
                'url' => route('admin.reservation-groups.show', $rooms->first()->reservation_group_id).'#attribuer',
            ])
            ->values();
    }

    /** How many employees are late, all groups together. */
    public static function count(): int
    {
        return Reservation::query()->lateGroupArrivals()->count();
    }
}
