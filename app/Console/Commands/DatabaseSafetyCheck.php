<?php

namespace App\Console\Commands;

use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Console\Command;

class DatabaseSafetyCheck extends Command
{
    protected $signature = 'db:safety-check {--expected= : Expected disposable database name}';

    protected $description = 'Report database identities and verify destructive-operation safety';

    public function handle(DestructiveDatabaseGuard $guard): int
    {
        try {
            $identities = $guard->identities();
            $this->components->info('DB SAFETY CHECK');
            $this->line("Environment: {$identities['environment']}");
            $this->line("Runtime: {$identities['runtime']['connection']} / {$identities['runtime']['database']} / {$identities['runtime']['user']}");
            $this->line("Owner: {$identities['owner']['connection']} / {$identities['owner']['database']} / {$identities['owner']['user']}");
            $approved = $guard->assertApproved($this->option('expected') ?: null, $identities);
            $this->components->info("APPROVED: {$approved['expected']} is disposable for {$approved['environment']}.");

            return self::SUCCESS;
        } catch (DatabaseSafetyException $exception) {
            $this->components->error("REFUSED: {$exception->getMessage()}");

            return self::FAILURE;
        }
    }
}
