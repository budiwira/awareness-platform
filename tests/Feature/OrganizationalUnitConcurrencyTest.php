<?php

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

test('concurrent membership moves converge on exactly one current Unit', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::factory()->make();
    $tenant->setConnection('pgsql_owner');
    $tenant->save();
    $admin = User::factory()->make(['tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $admin->setConnection('pgsql_owner');
    $admin->save();
    $learner = User::factory()->make(['tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $learner->setConnection('pgsql_owner');
    $learner->save();
    $unitIds = collect(['finance' => 'Finance', 'hr' => 'HR'])->map(fn (string $name, string $code): int => $owner->table('organizational_units')->insertGetId([
        'tenant_id' => $tenant->id, 'code' => $code, 'name' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
    $prefix = 'organizational-membership-race-'.bin2hex(random_bytes(5));
    $startPath = sys_get_temp_dir()."/{$prefix}.start";
    $readyPaths = [sys_get_temp_dir()."/{$prefix}-0.ready", sys_get_temp_dir()."/{$prefix}-1.ready"];
    $environment = [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => config('database.connections.pgsql.database'),
        'DB_OWNER_DATABASE' => config('database.connections.pgsql_owner.database'),
        'DB_URL' => '',
        'DB_USERNAME' => env('DB_APP_USERNAME'),
        'DB_PASSWORD' => env('DB_APP_PASSWORD'),
        'COURSE_TEST_DATABASE' => getenv('COURSE_TEST_DATABASE'),
        'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'),
    ];
    $processes = [];

    try {
        foreach (array_values($unitIds->all()) as $index => $unitId) {
            $process = new Process([
                PHP_BINARY,
                base_path('tests/Support/organizational-membership-worker.php'),
                (string) $tenant->id,
                (string) $admin->id,
                (string) $learner->id,
                (string) $unitId,
                $readyPaths[$index],
                $startPath,
                "{$prefix}-{$index}",
            ], base_path(), env: $environment, timeout: 20);
            $process->start();
            $processes[] = $process;
        }
        $deadline = microtime(true) + 10;
        while ((! is_file($readyPaths[0]) || ! is_file($readyPaths[1])) && microtime(true) < $deadline) {
            usleep(20000);
        }
        expect(is_file($readyPaths[0]))->toBeTrue()->and(is_file($readyPaths[1]))->toBeTrue();
        file_put_contents($startPath, 'start');
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        }

        $memberships = $owner->table('organizational_unit_memberships')->where('tenant_id', $tenant->id)->where('user_id', $learner->id)->get();
        expect($memberships)->toHaveCount(1)
            ->and($unitIds->contains((int) $memberships->sole()->organizational_unit_id))->toBeTrue()
            ->and($owner->table('audit_logs')->where('tenant_id', $tenant->id)->whereIn('action', ['organizational_unit.membership_assigned', 'organizational_unit.membership_changed'])->count())->toBe(2);
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        foreach ([$startPath, ...$readyPaths] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $owner->table('audit_logs')->where('tenant_id', $tenant->id)->delete();
        $owner->table('organizational_unit_memberships')->where('tenant_id', $tenant->id)->delete();
        $owner->table('organizational_units')->where('tenant_id', $tenant->id)->delete();
        $owner->table('users')->where('tenant_id', $tenant->id)->delete();
        $owner->table('tenants')->where('id', $tenant->id)->delete();
    }
});
