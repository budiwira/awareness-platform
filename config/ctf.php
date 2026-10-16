<?php

return [
    'submissions_per_minute' => (int) env('CTF_SUBMISSIONS_PER_MINUTE', 5),

    'verification' => [
        'current_key_version' => 1,
        'keys' => [
            1 => env('CTF_FLAG_VERIFICATION_KEY_V1'),
        ],
    ],
];
