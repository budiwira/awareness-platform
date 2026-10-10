<?php

namespace Tests\Concerns;

use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;

trait RefreshDatabaseSafely
{
    use RefreshDatabase {
        refreshDatabase as private refreshApprovedDatabase;
    }

    public function refreshDatabase(): void
    {
        $this->app->make(DestructiveDatabaseGuard::class)->assertApproved('awareness_testing');
        $this->refreshApprovedDatabase();
    }
}
