<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ctf_challenges', function (Blueprint $table) {
            $table->string('flag_hash')->nullable()->after('points');
        });

        DB::table('ctf_challenges')
            ->select(['id', 'flag'])
            ->orderBy('id')
            ->eachById(function (object $challenge): void {
                DB::table('ctf_challenges')
                    ->where('id', $challenge->id)
                    ->update([
                        // Preserve the existing trim + case-insensitive product rule.
                        'flag_hash' => Hash::make(strtolower(trim((string) $challenge->flag))),
                    ]);
            });

        DB::statement('ALTER TABLE ctf_challenges ALTER COLUMN flag_hash SET NOT NULL');

        Schema::table('ctf_challenges', function (Blueprint $table) {
            $table->dropColumn('flag');
        });

        Schema::table('ctf_solves', function (Blueprint $table) {
            $table->foreign('tenant_id', 'ctf_solves_tenant_fk')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'user_id'], 'ctf_solves_tenant_user_fk')
                ->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
        });

        DB::statement('DROP POLICY IF EXISTS ctf_solves_tenant_isolation ON ctf_solves');
        DB::statement('DROP POLICY IF EXISTS ctf_solves_select ON ctf_solves');
        DB::statement('DROP POLICY IF EXISTS ctf_solves_insert ON ctf_solves');
        DB::statement('DROP POLICY IF EXISTS ctf_solves_super_update ON ctf_solves');
        DB::statement('DROP POLICY IF EXISTS ctf_solves_super_delete ON ctf_solves');
        DB::statement("CREATE POLICY ctf_solves_select ON ctf_solves FOR SELECT USING (tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid OR NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement("CREATE POLICY ctf_solves_insert ON ctf_solves FOR INSERT WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin' OR (NULLIF(current_setting('app.role', true), '') = 'user' AND tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid AND user_id = NULLIF(current_setting('app.user_id', true), '')::bigint))");
        DB::statement("CREATE POLICY ctf_solves_super_update ON ctf_solves FOR UPDATE USING (NULLIF(current_setting('app.role', true), '') = 'super_admin') WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement("CREATE POLICY ctf_solves_super_delete ON ctf_solves FOR DELETE USING (NULLIF(current_setting('app.role', true), '') = 'super_admin')");

        DB::statement('DROP POLICY IF EXISTS ctf_challenges_write_policy ON ctf_challenges');
        DB::statement('DROP POLICY IF EXISTS ctf_challenges_select_policy ON ctf_challenges');
        DB::statement('DROP POLICY IF EXISTS ctf_challenges_insert_policy ON ctf_challenges');
        DB::statement("CREATE POLICY ctf_challenges_select_policy ON ctf_challenges FOR SELECT USING ((is_active = true AND status = 'published') OR NULLIF(current_setting('app.role', true), '') = 'super_admin')");
        DB::statement("CREATE POLICY ctf_challenges_insert_policy ON ctf_challenges FOR INSERT WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin')");
    }

    public function down(): void
    {
        throw new LogicException('Migrasi hash flag CTF tidak dapat di-rollback karena plaintext telah dihapus secara permanen.');
    }
};
