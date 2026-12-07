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
    | Scheduled maintenance.
    | Production is locked here in the code, by its address: no environment variable, key or cookie opens it.
    | To open production again, remove its address from this list (a code change, on the owner's word).
    | Any other environment (staging) is open unless SAHRA_MAINTENANCE=true.
    */
    // production opened on the owner's word (Dec 7, 2026). To lock it again: ['sahra-production']
    'locked_hosts' => [],
    'maintenance' => filter_var(env('SAHRA_MAINTENANCE', false), FILTER_VALIDATE_BOOLEAN),
];
