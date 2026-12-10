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

    /*
    | Capacity of the WebSocket plan (Laravel Cloud, Reverb). The 100-connection plan allows 200,000 messages a
    | day, and every message delivered to a phone counts. /api/health warns at 70% and the alert fires at 90%.
    */
    'ws_max_connections' => (int) env('SAHRA_WS_MAX_CONNECTIONS', 100),
    'ws_daily_messages' => (int) env('SAHRA_WS_DAILY_MESSAGES', 200000),

    /*
    | Where alerts go the moment something starts to break (a URL that takes a POST with the text, such as an
    | ntfy.sh topic: https://ntfy.sh/<a long secret name>). Empty: alerts only show in /api/health and the logs.
    */
    'alert_webhook' => env('SAHRA_ALERT_WEBHOOK'),
];
