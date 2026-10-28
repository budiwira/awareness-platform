<?php

use Tests\Support\CourseTestDatabaseIdentity;
use Tests\TestCase;

uses(TestCase::class);

it('proves both configured Course test connections use the isolated database and correct roles', function () {
    $identity = CourseTestDatabaseIdentity::assert();
    $expectedDatabase = config('database.connections.pgsql.database');

    expect($identity['runtime'])
        ->toMatchArray([
            'connection' => 'pgsql',
            'database' => $expectedDatabase,
            'user' => config('database.connections.pgsql.username'),
        ])
        ->and($identity['owner'])
        ->toMatchArray([
            'connection' => 'pgsql_owner',
            'database' => $expectedDatabase,
            'user' => config('database.connections.pgsql_owner.username'),
        ]);
});
