<?php

namespace Tests\Concerns;

use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;

trait RefreshDatabaseSafely
{
    use RefreshDatabase {
        refreshDatabase as private refreshApprovedDatabase;
        migrateDatabases as private migrateFrameworkDatabases;
    }

    public function refreshDatabase(): void
    {
        $expectedDatabase = config('database.connections.pgsql.database');
        $this->app->make(DestructiveDatabaseGuard::class)->assertApproved($expectedDatabase);
        $this->refreshApprovedDatabase();
    }

    protected function migrateDatabases()
    {
        if (getenv('COURSE_TEST_DATABASE') === 'awareness_course_testing') {
            $this->artisan('migrate:fresh', array_merge(
                $this->migrateFreshUsing(),
                ['--database' => 'pgsql_owner'],
            ));

            return;
        }

        $this->migrateFrameworkDatabases();
    }
}
