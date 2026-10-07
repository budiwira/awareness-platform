<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var list<string> */
    private array $features = [
        'training',
        'case_studies',
        'ttx',
        'ctf',
        'phishing',
        'reports_export',
    ];

    public function up(): void
    {
        $connection = $this->connection();
        $trial = $connection->table('packages')->where('slug', 'trial')->first();

        if ($trial !== null && ! $this->isCanonicalTrial($trial)) {
            throw new RuntimeException('The trial package slug already exists with a non-canonical manifest.');
        }

        if ($trial === null) {
            $connection->table('packages')->insert([
                'name' => 'Trial',
                'slug' => 'trial',
                'price_monthly' => 0,
                'max_users' => 5,
                'features' => json_encode($this->features, JSON_THROW_ON_ERROR),
                'includes_all_modules' => true,
                'is_active' => true,
                'is_free' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $connection->statement('DROP POLICY IF EXISTS package_course_select_policy ON package_course');
        $connection->statement(<<<'SQL'
            CREATE POLICY package_course_select_policy ON package_course
            FOR SELECT USING (
                (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users AS actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin'
                          AND actor.is_active = true
                          AND actor.deleted_at IS NULL
                    )
                )
                OR
                (
                    NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                    AND EXISTS (
                        SELECT 1 FROM subscriptions AS subscription
                        WHERE subscription.package_id = package_course.package_id
                          AND subscription.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                          AND subscription.status = 'active'
                          AND subscription.started_at <= CURRENT_TIMESTAMP
                          AND (subscription.ends_at IS NULL OR subscription.ends_at > CURRENT_TIMESTAMP)
                    )
                )
            )
        SQL);
    }

    public function down(): void
    {
        $connection = $this->connection();

        $connection->statement('DROP POLICY IF EXISTS package_course_select_policy ON package_course');
        $connection->statement(<<<'SQL'
            CREATE POLICY package_course_select_policy ON package_course
            FOR SELECT USING (
                (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users AS actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin'
                          AND actor.is_active = true
                          AND actor.deleted_at IS NULL
                    )
                )
                OR
                (
                    NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                    AND EXISTS (
                        SELECT 1 FROM subscriptions AS subscription
                        WHERE subscription.package_id = package_course.package_id
                          AND subscription.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                          AND subscription.status = 'active'
                    )
                )
            )
        SQL);

        $trial = $connection->table('packages')->where('slug', 'trial')->first();
        if ($trial !== null && $this->isCanonicalTrial($trial)) {
            $used = $connection->table('subscriptions')->where('package_id', $trial->id)->exists()
                || $connection->table('package_module')->where('package_id', $trial->id)->exists()
                || $connection->table('package_course')->where('package_id', $trial->id)->exists();

            if (! $used) {
                $connection->table('packages')->where('id', $trial->id)->delete();
            }
        }
    }

    private function isCanonicalTrial(object $package): bool
    {
        $features = json_decode((string) $package->features, true, flags: JSON_THROW_ON_ERROR);
        sort($features);
        $expected = $this->features;
        sort($expected);

        return $package->name === 'Trial'
            && (int) $package->price_monthly === 0
            && (int) $package->max_users === 5
            && $features === $expected
            && (bool) $package->includes_all_modules
            && (bool) $package->is_active
            && ! (bool) $package->is_free;
    }

    private function connection(): Connection
    {
        return DB::connection($this->getConnection() ?: config('database.default'));
    }
};
