<?php

return [
    'flagship_demo_marker' => env('FLAGSHIP_DEMO'),
    'approved_targets' => [
        'testing' => ['awareness_testing', 'awareness_course_testing'],
        'e2e' => 'awareness_e2e',
        'flagship-demo' => 'awareness_flagship_demo',
    ],
    'destructive_commands' => [
        'db:wipe',
        'migrate:fresh',
        'migrate:refresh',
        'migrate:reset',
        'migrate:rollback',
    ],
    'connections' => [
        'runtime' => 'pgsql',
        'owner' => 'pgsql_owner',
    ],
];
