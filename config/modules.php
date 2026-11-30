<?php

/*
 * Modules of the installation (offre commerciale, 2026-11-30). The Prestataire (the software
 * provider's account) switches them in Configuration → Modules — stored in the `settings` table
 * (key module_website) and layered over this file by App\Support\HotelSettings. The environment
 * value below is only the starting point of a new installation, until the first change there.
 * The services offered and « Commandes » live on the same page (config/hotel.php: services, orders).
 * Read through App\Support\Modules.
 */
return [

    // « Gestion + Site » (true, the default: installations made before the offers keep their site)
    // or « Gestion » only (false): the public pages answer 404 and "/" opens the application;
    // the « Site web » menus and the online booking requests are hidden. The guests' /demande page
    // (lobby QR code) belongs to the application and stays. Nothing is deleted: switching it back
    // on brings everything back.
    'website' => filter_var(env('HOTEL_WEBSITE', true), FILTER_VALIDATE_BOOL),

];
