<?php

use Tests\Support\CourseTestDatabaseIdentity;
use Tests\TestCase;

uses(TestCase::class);

it('proves both configured Course test connections use the isolated database and correct roles', function () {
    $identity = CourseTestDatabaseIdentity::assert();

    expect($identity['runtime'])
        ->toMatchArray([
            'connection' => 'pgsql',
            'database' => 'awareness_course_testing',
            'user' => config('database.connections.pgsql.username'),
        ])
        ->and($identity['owner'])
        ->toMatchArray([
            'connection' => 'pgsql_owner',
            'database' => 'awareness_course_testing',
            'user' => config('database.connections.pgsql_owner.username'),
        ]);
});
