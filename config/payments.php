<?php

return [
    'webhook_secrets' => [
        'moonstamp' => env('MOONSTAMP_WEBHOOK_SECRET'),
        'paperorbit' => env('PAPERORBIT_WEBHOOK_SECRET'),
    ],
];
