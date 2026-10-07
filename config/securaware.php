<?php

return [
    'trial' => [
        'package_slug' => env('SECURAWARE_TRIAL_PACKAGE_SLUG', 'trial'),
        'duration_days' => (int) env('SECURAWARE_TRIAL_DURATION_DAYS', 14),
        'registration_limits' => [
            'email_per_hour' => (int) env('SECURAWARE_TRIAL_EMAIL_LIMIT', 3),
            'ip_per_hour' => (int) env('SECURAWARE_TRIAL_IP_LIMIT', 20),
        ],
    ],
];
