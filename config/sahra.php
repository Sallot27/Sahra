<?php

return [
    /*
    | private:    everything, including the film, Disney and Spacetoon categories
    |             (for the owner's own gatherings).
    | commercial: only original content, safe to sell or publish.
    */
    'edition' => env('SAHRA_EDITION', 'private') === 'commercial' ? 'commercial' : 'private',

    // 🤖 test bots in the lobby: only where SAHRA_BOTS=true (the staging environment); never on production
    'bots' => filter_var(env('SAHRA_BOTS', false), FILTER_VALIDATE_BOOLEAN),

    /*
    | Optional purchase codes for opening a room on the big screen, comma
    | separated (e.g. SAHRA_HOST_CODES=SAHRA-7K2Q,SAHRA-PARTY). Players never
    | need a code. Leave empty to let anyone host.
    */
    'host_codes' => array_values(array_filter(array_map(
        fn ($c) => strtoupper(trim($c)),
        explode(',', (string) env('SAHRA_HOST_CODES', ''))
    ))),

    /*
    | Email shown on the privacy page for questions and reports (optional).
    */
    'contact' => env('SAHRA_CONTACT_EMAIL'),

    /*
    | Scheduled maintenance: the whole site shows the maintenance page (on by default).
    | Set SAHRA_MAINTENANCE=false to open it. SAHRA_BYPASS_KEY (optional) lets the owner in
    | by opening /?key=THE_KEY once.
    */
    'maintenance' => filter_var(env('SAHRA_MAINTENANCE', true), FILTER_VALIDATE_BOOLEAN),
    'bypass_key' => (string) env('SAHRA_BYPASS_KEY', ''),
];
