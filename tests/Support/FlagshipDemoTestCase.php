<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class FlagshipDemoTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('pgsql');
        $this->artisan('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true])->assertSuccessful();
        parent::tearDown();
    }
}
