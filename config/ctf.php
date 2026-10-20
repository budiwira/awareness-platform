<?php

return [
    'submissions_per_minute' => (int) env('CTF_SUBMISSIONS_PER_MINUTE', 5),

    'event_actor_submissions_per_minute' => (int) env('CTF_EVENT_ACTOR_SUBMISSIONS_PER_MINUTE', 5),

    'event_team_submissions_per_minute' => (int) env('CTF_EVENT_TEAM_SUBMISSIONS_PER_MINUTE', 20),

    'verification' => [
        'current_key_version' => 1,
        'keys' => [
            1 => env('CTF_FLAG_VERIFICATION_KEY_V1'),
        ],
    ],
];
