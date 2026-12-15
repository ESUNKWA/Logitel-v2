<?php

/*
 * Hotel business rules. Pricing formulas match the four optional rates of a room type
 * (room_types.hourly_rate / day_rate / night_rate / stay_rate).
 *
 * These are only the defaults: every value below can be changed by the manager in
 * Configuration → Paramètres (stored in the `settings` table and applied over this config at
 * boot by App\Support\HotelSettings). Always read them through config('hotel.*').
 */
return [

    // "Journée commerciale" (business day): starts at this time and ends one minute before
    // it the next day (06:00 → 05:59). Used for "today" figures, monthly revenue, invoice dates.
    'business_day_start' => '06:00',

    // "Nuitée": arrival from this time, departure by this time the next day.
    'night' => [
        'from' => '22:00',
        'until' => '12:00',
    ],

    // "Journée": a fixed block of this many hours (e.g. in at 08:00, out at 14:00).
    'day_hours' => 6,

    // "Séjour": priced per period of at least this many hours.
    'stay_min_hours' => 24,

    // "Séjour" of the room types ticked « fin le lendemain à heure fixe »: departure at this time
    // the day after the arrival (N séjours = N days later), whatever the arrival time.
    'stay_checkout_time' => '12:00',

    // Mandatory cleaning time between two stays in the same room (minutes; 0 = none): a stay
    // ending at 12:00 lets the next one start at 12:30 at the earliest.
    'cleaning_buffer_minutes' => 30,

    // « Prise de service »: receptionists (role granting duty.take, never the Gérant) must take
    // the service of the business day before working; every sale of the day is theirs.
    'duty_required' => true,

    // A guest's room request made from their phone (public page /demande) holds the room for
    // this many minutes; past that, if the réception hasn't handled it, the room is released.
    'request_expiry_minutes' => 30,

    // Group bookings: a room still waiting for its employee is flagged « en retard » (silent alert
    // for the Réception and the Gérant) this many minutes after its planned arrival.
    'group_arrival_grace_minutes' => 60,

    // Affectations deleted by the Gérant wait this many days in the « Corbeille » (restorable),
    // then are erased for good automatically (the deletion log stays).
    'trash_retention_days' => 30,

    // Hotel identity & contact details (Configuration → Hôtel), read through App\Support\HotelInfo:
    // receipt, back-office, guest request pages and the public site's contact blocks.
    // Empty values are simply not displayed.
    'info' => [
        'name' => 'Ekwatech Hôtel Management System',
        'tagline' => '',
        'phone' => '',
        'phone2' => '',
        'whatsapp' => '',
        'email' => '',
        'website' => '',
        'address' => '',
        'city' => 'Abidjan',
        'country' => "Côte d'Ivoire",
        'rccm' => '',
        'ncc' => '',
        'tax_regime' => '',
        'legal_other' => '',
        'facebook' => '',
        'instagram' => '',
        'logo' => '',                  // path on the public disk (uploaded in Configuration → Hôtel)
        'login_background' => '',      // staff login page photo, same place (empty = navy gradient)
    ],

    // Services offered besides the accommodation (Configuration → Hôtel), comma-separated
    // Department values: restauration, bar, plage_piscine, evenements. Empty = none (client decision,
    // 2026-11-27: every hotel ticks its own); a service not offered is hidden and blocked.
    'services' => '',

    // « Commandes » (customers' notes at the restaurant and the bar, client request 2026-11-28): an
    // option each hotel ticks in Configuration → Hôtel (client decision, 2026-11-29: off by default);
    // needs the restaurant or the bar. '1' = on.
    'orders' => '',

    // « Formation » menu entry: address of the training (UAT) environment, opened in a new tab.
    // Editable in Configuration → Paramètres; empty = no menu entry.
    'training_url' => env('TRAINING_URL', ''),

    // Customer receipt (thermal ticket printed after an affectation / a réservation).
    'receipt' => [
        'width' => 80,                 // roll width in mm: 58 or 80
        'footer' => 'Merci de votre visite et à bientôt !',
    ],

];
