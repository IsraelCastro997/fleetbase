<?php

return [
    'arrival_dwell_seconds' => env('MANDADITOS_ARRIVAL_DWELL_SECONDS'),
    'external_notifications' => (bool) env('MANDADITOS_EXTERNAL_NOTIFICATIONS', false),
    'approved_drivers' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MANDADITOS_APPROVED_DRIVER_UUIDS', ''))
    ))),
];
