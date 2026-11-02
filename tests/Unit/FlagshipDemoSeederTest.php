<?php

use App\Models\CourseAssignment;
use App\Models\CtfEvent;
use App\Models\Package;
use App\Models\Tenant;
use App\Models\TtxScore;
use App\Models\TtxSession;
use App\Models\User;
use App\Services\TenantEntitlement;
use Database\Seeders\FlagshipDemoSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FlagshipDemoTestCase;

uses(FlagshipDemoTestCase::class);

test('flagship demo provisions the exact isolated three pillar starting contract', function () {
    DB::setDefaultConnection('pgsql_owner');
    $this->artisan('db:seed', ['--class' => FlagshipDemoSeeder::class, '--force' => true])->assertSuccessful();

    expect(Tenant::count())->toBe(3)
        ->and(User::where('role', 'tenant_admin')->count())->toBe(3)
        ->and(User::where('role', 'user')->count())->toBe(12)
        ->and(User::where('tenant_id', null)->where('role', 'super_admin')->count())->toBe(1);

    $entitlement = app(TenantEntitlement::class);
    Tenant::orderBy('name')->get()->each(function (Tenant $tenant) use ($entitlement): void {
        expect($tenant->users()->where('role', 'tenant_admin')->count())->toBe(1)
            ->and($tenant->users()->where('role', 'user')->count())->toBe(4)
            ->and($entitlement->hasFeature($tenant, 'training'))->toBeTrue()
            ->and($entitlement->hasFeature($tenant, 'ctf'))->toBeTrue()
            ->and($entitlement->hasFeature($tenant, 'ttx'))->toBeTrue();
    });
    $enterprise = Package::where('slug', 'enterprise')->sole();
    expect($enterprise->courses()->whereHas('currentPublishedVersion', fn ($query) => $query
        ->where('title', 'Waspada Phishing untuk Tim Finance'))->exists())->toBeTrue();

    $tenant = Tenant::where('slug', FlagshipDemoSeeder::PRIMARY_TENANT_SLUG)->sole();
    $foreign = Tenant::where('slug', 'arunika-services')->sole();
    $andi = User::where('email', FlagshipDemoSeeder::PRIMARY_LEARNER_EMAIL)->sole();
    $maya = User::where('email', FlagshipDemoSeeder::PRIMARY_ADMIN_EMAIL)->sole();
    $assignment = CourseAssignment::where('tenant_id', $tenant->id)->where('learner_id', $andi->id)->sole();
    expect($assignment->status->value)->toBe('assigned')
        ->and($assignment->started_at)->toBeNull()
        ->and($assignment->completed_at)->toBeNull()
        ->and($assignment->quizAttempts()->count())->toBe(0)
        ->and(DB::table('ctf_solves')->where('tenant_id', $tenant->id)->where('user_id', $andi->id)->count())->toBe(0)
        ->and(DB::table('ctf_event_solves')->where('tenant_id', $tenant->id)->where('solved_by_user_id', $andi->id)->count())->toBe(0);

    $event = CtfEvent::where('tenant_id', $tenant->id)->where('title', 'Event Aktif: Investigasi Individu')->sole();
    expect($event->status->value)->toBe('active')
        ->and($event->participants()->where('user_id', $andi->id)->exists())->toBeTrue();
    $session = TtxSession::where('tenant_id', $tenant->id)->where('title', 'Sesi Utama: Kompromi Kredensial Finance')->sole();
    expect($session->status->value)->toBe('ready')
        ->and($session->started_at)->toBeNull()
        ->and($session->completed_at)->toBeNull()
        ->and($session->created_by)->toBe($maya->id)
        ->and($session->participants()->where('user_id', $andi->id)->exists())->toBeTrue()
        ->and(TtxScore::where('tenant_id', $tenant->id)->exists())->toBeFalse();

    $owner = DB::connection('pgsql_owner');
    foreach (['SECURAWARE{otorisasi_objek_server}', 'FLAG{securaware-pay.example}'] as $rawFlag) {
        expect($owner->table('ctf_challenges')->whereRaw('title || coalesce(description, ?) like ?', ['', "%{$rawFlag}%"])->exists())->toBeFalse()
            ->and($owner->table('ctf_challenge_versions')->whereRaw('title || coalesce(description, ?) like ?', ['', "%{$rawFlag}%"])->exists())->toBeFalse();
    }
    expect($owner->table('ctf_challenge_version_verifiers')->count())->toBeGreaterThan(0)
        ->and(User::where('email', 'fajar.nugroho@nusantara.demo.example')->value('show_on_leaderboard'))->toBeFalse();

    $connection = config('database.connections.pgsql');
    $pdo = new PDO(sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        $connection['host'], $connection['port'], $connection['database'],
    ), env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $context = $pdo->prepare("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)");
    $context->execute([$tenant->id, (string) $andi->id]);
    foreach (['users', 'course_assignments', 'ctf_events', 'ttx_sessions'] as $table) {
        $statement = $pdo->prepare("SELECT count(*) FROM {$table} WHERE tenant_id = ?");
        $statement->execute([$foreign->id]);
        expect((int) $statement->fetchColumn())->toBe(0);
    }

    DB::setDefaultConnection('pgsql');
});
