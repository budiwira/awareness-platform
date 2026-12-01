<?php

return [
    'password' => env('FLAGSHIP_DEMO_PASSWORD'),
    'ctf_flags' => [
        'idor' => env('FLAGSHIP_DEMO_CTF_FLAG_IDOR'),
        'spraying' => env('FLAGSHIP_DEMO_CTF_FLAG_SPRAYING'),
        'bec' => env('FLAGSHIP_DEMO_CTF_FLAG_BEC'),
    ],
];
