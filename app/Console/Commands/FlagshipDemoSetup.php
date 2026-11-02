<?php

namespace App\Console\Commands;

use App\Models\CourseAssignment;
use App\Models\CtfEvent;
use App\Models\Tenant;
use App\Models\TtxSession;
use App\Models\User;
use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\DestructiveDatabaseGuard;
use App\Support\Database\FlagshipDemoSafety;
use Database\Seeders\FlagshipDemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class FlagshipDemoSetup extends Command
{
    protected $signature = 'flagship-demo:setup';

    protected $description = 'Reset and provision the isolated integrated flagship demo database';

    public function handle(DestructiveDatabaseGuard $guard): int
    {
        try {
            $approved = FlagshipDemoSafety::assertReady($guard);
        } catch (DatabaseSafetyException $exception) {
            $this->components->error("SAFETY REFUSAL: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->components->info("Approved isolated reset: {$approved['expected']}");
        DB::setDefaultConnection('pgsql_owner');
        $migrationExit = Artisan::call('migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]);
        $this->output->write(Artisan::output());
        if ($migrationExit !== self::SUCCESS) {
            return self::FAILURE;
        }

        $seedExit = Artisan::call('db:seed', ['--class' => FlagshipDemoSeeder::class, '--force' => true]);
        $this->output->write(Artisan::output());
        if ($seedExit !== self::SUCCESS || ! $this->verifyContract()) {
            $this->components->error('Flagship demo verification failed.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->components->info('FLAGSHIP DEMO READY');
        $this->line('Database: '.FlagshipDemoSafety::DATABASE);
        $this->line('URL: http://127.0.0.1:8012');
        $this->line('Password semua akun demo: password');
        $this->line('Primary Tenant Admin: '.FlagshipDemoSeeder::PRIMARY_ADMIN_EMAIL);
        $this->line('Primary Learner: '.FlagshipDemoSeeder::PRIMARY_LEARNER_EMAIL);

        return self::SUCCESS;
    }

    private function verifyContract(): bool
    {
        $primary = Tenant::where('slug', FlagshipDemoSeeder::PRIMARY_TENANT_SLUG)->first();
        $andi = User::where('email', FlagshipDemoSeeder::PRIMARY_LEARNER_EMAIL)->first();

        return Tenant::count() === 3
            && User::where('role', 'tenant_admin')->count() === 3
            && User::where('role', 'user')->count() === 12
            && $primary !== null
            && $andi !== null
            && CourseAssignment::where('tenant_id', $primary->id)->where('learner_id', $andi->id)->where('status', 'assigned')->exists()
            && CtfEvent::where('tenant_id', $primary->id)->where('title', 'Event Aktif: Investigasi Individu')->where('status', 'active')->exists()
            && TtxSession::where('tenant_id', $primary->id)->where('title', 'Sesi Utama: Kompromi Kredensial Finance')->where('status', 'ready')->exists();
    }
}
