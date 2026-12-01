<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CtfEvent;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxInject;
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
        $this->line('Credentials are supplied through private runtime configuration; values are not displayed.');
        $this->line('Platform Admin: '.FlagshipDemoSeeder::PLATFORM_ADMIN_EMAIL);
        $this->line('Primary Tenant Admin: '.FlagshipDemoSeeder::PRIMARY_ADMIN_EMAIL);
        $this->line('Primary Learner: '.FlagshipDemoSeeder::PRIMARY_LEARNER_EMAIL);

        return self::SUCCESS;
    }

    private function verifyContract(): bool
    {
        $primary = Tenant::where('slug', FlagshipDemoSeeder::PRIMARY_TENANT_SLUG)->first();
        $andi = User::where('email', FlagshipDemoSeeder::PRIMARY_LEARNER_EMAIL)->first();
        $owner = DB::connection('pgsql_owner');

        return Tenant::count() === 3
            && User::where('role', 'tenant_admin')->count() === 3
            && User::where('role', 'user')->count() === 6
            && User::whereNull('tenant_id')->where('role', 'super_admin')->count() === 1
            && $primary !== null
            && $andi !== null
            && Course::whereNotNull('current_published_version_id')->count() === 3
            && CourseAssignment::count() === 6
            && CourseAssignment::where('status', 'assigned')->whereNull('started_at')->whereNull('completed_at')->count() === 6
            && $owner->table('course_versions')->where('state', 'published')->count() === 3
            && $owner->table('article_contents')->count() === 9
            && $owner->table('quiz_questions')->count() === 36
            && TtxExercise::count() === 3
            && TtxInject::count() === 12
            && TtxSession::where('status', 'ready')->count() === 3
            && $owner->table('ttx_session_participants')->count() === 6
            && $owner->table('ttx_session_responsibility_assignments')->count() > 0
            && CtfEvent::count() === 3
            && CtfEvent::where('status', 'active')->count() === 3
            && $owner->table('ctf_challenges')->count() === 3
            && $owner->table('ctf_challenge_versions')->where('state', 'published')->count() === 3
            && $owner->table('ctf_event_challenges')->count() === 9
            && $owner->table('ctf_event_participants')->count() === 6
            && $owner->table('quiz_attempts')->count() === 0
            && $owner->table('ctf_solves')->count() === 0
            && $owner->table('ctf_event_solves')->count() === 0
            && $owner->table('ttx_scores')->count() === 0
            && $owner->table('phishing_campaigns')->count() === 0;
    }
}
