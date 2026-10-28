<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizational_units', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->string('code', 100);
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id'], 'organizational_units_tenant_id_unique');
            $table->unique(['tenant_id', 'code'], 'organizational_units_tenant_code_unique');
            $table->index(['tenant_id', 'is_active', 'name']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete();
        });

        Schema::create('organizational_unit_memberships', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->foreignId('organizational_unit_id');
            $table->foreignId('user_id');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'user_id'], 'organizational_memberships_one_unit_per_user');
            $table->index(['tenant_id', 'organizational_unit_id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'organizational_unit_id'], 'organizational_memberships_unit_tenant_fk')
                ->references(['tenant_id', 'id'])->on('organizational_units')->restrictOnDelete();
            $table->foreign(['tenant_id', 'user_id'], 'organizational_memberships_user_tenant_fk')
                ->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
        });

        DB::statement("ALTER TABLE organizational_units ADD CONSTRAINT organizational_units_code_normalized_check CHECK (code = lower(btrim(code)) AND code ~ '^[a-z0-9]+(?:-[a-z0-9]+)*$')");
        DB::statement("ALTER TABLE organizational_units ADD CONSTRAINT organizational_units_name_check CHECK (btrim(name) <> '')");
        DB::statement("ALTER TABLE organizational_units ADD CONSTRAINT organizational_units_description_check CHECK (description IS NULL OR btrim(description) <> '')");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_organizational_unit_identity()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.tenant_id IS DISTINCT FROM NEW.tenant_id OR OLD.code IS DISTINCT FROM NEW.code THEN
                    RAISE EXCEPTION 'Organizational Unit tenant and code are immutable.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement('CREATE TRIGGER organizational_units_identity_immutable BEFORE UPDATE ON organizational_units FOR EACH ROW EXECUTE FUNCTION enforce_organizational_unit_identity()');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_organizational_membership_invariants()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE unit_active boolean;
            BEGIN
                IF TG_OP = 'UPDATE' AND (OLD.tenant_id IS DISTINCT FROM NEW.tenant_id OR OLD.user_id IS DISTINCT FROM NEW.user_id) THEN
                    RAISE EXCEPTION 'Organizational membership tenant and user are immutable.' USING ERRCODE = '23514';
                END IF;

                SELECT is_active INTO unit_active
                FROM organizational_units
                WHERE tenant_id = NEW.tenant_id AND id = NEW.organizational_unit_id;

                IF unit_active IS DISTINCT FROM true THEN
                    RAISE EXCEPTION 'The Organizational Unit must be active.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement('CREATE TRIGGER organizational_memberships_invariants BEFORE INSERT OR UPDATE ON organizational_unit_memberships FOR EACH ROW EXECUTE FUNCTION enforce_organizational_membership_invariants()');

        $this->enableRls();
    }

    private function enableRls(): void
    {
        foreach (['organizational_units', 'organizational_unit_memberships'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("REVOKE ALL ON {$table} FROM PUBLIC");
            DB::statement("REVOKE ALL ON {$table} FROM awareness_app");
        }

        foreach (['organizational_units', 'organizational_unit_memberships'] as $table) {
            $activeTenantAdmin = <<<SQL
                {$table}.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                AND NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                AND EXISTS (
                    SELECT 1 FROM users actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.tenant_id = {$table}.tenant_id
                      AND actor.role = 'tenant_admin'
                      AND actor.is_active = true
                      AND actor.deleted_at IS NULL
                )
            SQL;
            DB::statement("CREATE POLICY {$table}_tenant_admin_select ON {$table} FOR SELECT USING ({$activeTenantAdmin})");
            DB::statement("CREATE POLICY {$table}_tenant_admin_insert ON {$table} FOR INSERT WITH CHECK ({$activeTenantAdmin})");
            DB::statement("CREATE POLICY {$table}_tenant_admin_update ON {$table} FOR UPDATE USING ({$activeTenantAdmin}) WITH CHECK ({$activeTenantAdmin})");

            if ($table === 'organizational_unit_memberships') {
                DB::statement("CREATE POLICY organizational_unit_memberships_tenant_admin_delete ON organizational_unit_memberships FOR DELETE USING ({$activeTenantAdmin})");
            }
        }

        DB::statement('GRANT SELECT, INSERT, UPDATE ON organizational_units TO awareness_app');
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON organizational_unit_memberships TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE organizational_units_id_seq, organizational_unit_memberships_id_seq TO awareness_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('organizational_unit_memberships');
        Schema::dropIfExists('organizational_units');
        DB::statement('DROP FUNCTION IF EXISTS enforce_organizational_membership_invariants()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_organizational_unit_identity()');
    }
};
