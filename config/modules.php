<?php

/*
 * What this installation was SOLD (offre commerciale, 2026-11-30) — set per hotel in the
 * environment (Coolify / .env.production) by Ekwatech, never in the application: the hotel's
 * manager can't switch a module on. What the hotel then uses among what it bought (services
 * offered, « Commandes »…) stays in Configuration → Hôtel. Read through App\Support\Modules.
 *
 * Changing a value needs a restart of the container (the config is cached at start-up).
 */
return [

    // « Gestion + Site » (true, the default: installations made before the offers keep their site)
    // or « Gestion » only (false): the public pages answer 404 and "/" opens the application;
    // the « Site web » menus and the online booking requests are hidden. The guests' /demande page
    // (lobby QR code) belongs to the application and stays. Nothing is deleted: switching it back
    // on brings everything back.
    'website' => filter_var(env('HOTEL_WEBSITE', true), FILTER_VALIDATE_BOOL),

];
