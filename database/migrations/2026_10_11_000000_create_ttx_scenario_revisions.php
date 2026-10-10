<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ttx_scenario_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scenario_template_id')->constrained('ttx_scenario_templates')->restrictOnDelete();
            $table->unsignedInteger('revision_number');
            $table->string('status', 20);
            $table->string('title', 255);
            $table->text('scenario')->nullable();
            $table->text('objectives')->nullable();
            $table->string('scope', 100)->nullable();
            $table->jsonb('capability_codes')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['scenario_template_id', 'revision_number'], 'ttx_scenario_revisions_number_unique');
            $table->unique(['id', 'scenario_template_id'], 'ttx_scenario_revisions_identity_unique');
        });

        Schema::create('ttx_scenario_revision_injects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('revision_id')->constrained('ttx_scenario_revisions')->cascadeOnDelete();
            $table->unsignedInteger('order');
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->jsonb('capability_codes')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->index(['revision_id', 'status']);
        });

        Schema::table('ttx_scenario_templates', function (Blueprint $table) {
            $table->unsignedInteger('next_revision_number')->default(1);
            $table->unsignedBigInteger('current_published_revision_id')->nullable();
            $table->unsignedBigInteger('current_draft_revision_id')->nullable();
        });

        Schema::table('ttx_exercises', function (Blueprint $table) {
            $table->unsignedBigInteger('source_scenario_revision_id')->nullable()->index();
        });

        DB::statement("ALTER TABLE ttx_scenario_revisions ADD CONSTRAINT ttx_scenario_revisions_status_check CHECK (status IN ('draft', 'published'))");
        DB::statement('ALTER TABLE ttx_scenario_revisions ADD CONSTRAINT ttx_scenario_revisions_number_check CHECK (revision_number > 0)');
        DB::statement("CREATE UNIQUE INDEX ttx_scenario_revisions_one_draft ON ttx_scenario_revisions (scenario_template_id) WHERE status = 'draft'");
        DB::statement("ALTER TABLE ttx_scenario_revision_injects ADD CONSTRAINT ttx_scenario_revision_injects_status_check CHECK (status IN ('active', 'archived'))");
        DB::statement('ALTER TABLE ttx_scenario_revision_injects ADD CONSTRAINT ttx_scenario_revision_injects_order_check CHECK ("order" > 0)');
        DB::statement("CREATE UNIQUE INDEX ttx_scenario_revision_injects_active_order_unique ON ttx_scenario_revision_injects (revision_id, \"order\") WHERE status = 'active'");

        $this->bootstrapExistingCatalog();
        $this->addPointerAndLineageConstraints();
        $this->createImmutabilityTriggers();
        $this->createPolicies();
        $this->grantRuntimePrivileges();
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS ttx_scenario_revision_injects_immutable ON ttx_scenario_revision_injects');
        DB::statement('DROP TRIGGER IF EXISTS ttx_scenario_revisions_immutable ON ttx_scenario_revisions');
        DB::statement('DROP TRIGGER IF EXISTS ttx_scenario_revision_pointers_valid ON ttx_scenario_templates');
        DB::statement('DROP FUNCTION IF EXISTS ttx_protect_published_scenario_revision_inject()');
        DB::statement('DROP FUNCTION IF EXISTS ttx_protect_published_scenario_revision()');
        DB::statement('DROP FUNCTION IF EXISTS ttx_validate_scenario_revision_pointers()');

        Schema::table('ttx_exercises', function (Blueprint $table) {
            $table->dropForeign('ttx_exercises_source_revision_identity_foreign');
            $table->dropIndex(['source_scenario_revision_id']);
            $table->dropColumn('source_scenario_revision_id');
        });

        Schema::table('ttx_scenario_templates', function (Blueprint $table) {
            $table->dropForeign('ttx_scenario_templates_published_revision_identity_foreign');
            $table->dropForeign('ttx_scenario_templates_draft_revision_identity_foreign');
            $table->dropColumn(['current_published_revision_id', 'current_draft_revision_id', 'next_revision_number']);
        });

        Schema::dropIfExists('ttx_scenario_revision_injects');
        Schema::dropIfExists('ttx_scenario_revisions');
    }

    private function bootstrapExistingCatalog(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO ttx_scenario_revisions (
                scenario_template_id, revision_number, status, title, scenario, objectives, scope,
                capability_codes, published_at, created_by, created_at, updated_at
            )
            SELECT template.id,
                   1,
                   CASE
                       WHEN template.status = 'published' THEN 'published'
                       WHEN template.status = 'draft' THEN 'draft'
                       WHEN EXISTS (
                           SELECT 1 FROM audit_logs audit
                           WHERE audit.action = 'ttx.scenario_template_published'
                             AND audit.subject_type = 'App\Models\TtxScenarioTemplate'
                             AND audit.subject_id = template.id::text
                       ) THEN 'published'
                       ELSE 'draft'
                   END,
                   template.title,
                   template.scenario,
                   template.objectives,
                   template.scope,
                   template.capability_codes,
                   (
                       SELECT MAX(audit.created_at) FROM audit_logs audit
                       WHERE audit.action = 'ttx.scenario_template_published'
                         AND audit.subject_type = 'App\Models\TtxScenarioTemplate'
                         AND audit.subject_id = template.id::text
                   ),
                   (
                       SELECT audit.actor_user_id FROM audit_logs audit
                       WHERE audit.action = 'ttx.scenario_template_created'
                         AND audit.subject_type = 'App\Models\TtxScenarioTemplate'
                         AND audit.subject_id = template.id::text
                       ORDER BY audit.id
                       LIMIT 1
                   ),
                   template.created_at,
                   template.updated_at
            FROM ttx_scenario_templates template
        SQL);

        DB::statement(<<<'SQL'
            INSERT INTO ttx_scenario_revision_injects (
                revision_id, "order", title, description, capability_codes, status, created_at, updated_at
            )
            SELECT revision.id,
                   inject."order",
                   inject.title,
                   inject.description,
                   inject.capability_codes,
                   inject.status,
                   inject.created_at,
                   inject.updated_at
            FROM ttx_scenario_inject_templates inject
            JOIN ttx_scenario_revisions revision
              ON revision.scenario_template_id = inject.scenario_template_id
             AND revision.revision_number = 1
        SQL);

        DB::statement(<<<'SQL'
            UPDATE ttx_scenario_templates template
            SET next_revision_number = 2,
                current_published_revision_id = CASE WHEN revision.status = 'published' THEN revision.id END,
                current_draft_revision_id = CASE WHEN revision.status = 'draft' THEN revision.id END
            FROM ttx_scenario_revisions revision
            WHERE revision.scenario_template_id = template.id
              AND revision.revision_number = 1
        SQL);
    }

    private function addPointerAndLineageConstraints(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE ttx_scenario_templates
            ADD CONSTRAINT ttx_scenario_templates_published_revision_identity_foreign
            FOREIGN KEY (current_published_revision_id, id)
            REFERENCES ttx_scenario_revisions (id, scenario_template_id)
            ON DELETE RESTRICT
        SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE ttx_scenario_templates
            ADD CONSTRAINT ttx_scenario_templates_draft_revision_identity_foreign
            FOREIGN KEY (current_draft_revision_id, id)
            REFERENCES ttx_scenario_revisions (id, scenario_template_id)
            ON DELETE RESTRICT
        SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE ttx_exercises
            ADD CONSTRAINT ttx_exercises_source_revision_identity_foreign
            FOREIGN KEY (source_scenario_revision_id, source_scenario_template_id)
            REFERENCES ttx_scenario_revisions (id, scenario_template_id)
            ON DELETE RESTRICT
        SQL);
    }

    private function createImmutabilityTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_validate_scenario_revision_pointers()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.current_published_revision_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM ttx_scenario_revisions revision
                    WHERE revision.id = NEW.current_published_revision_id
                      AND revision.scenario_template_id = NEW.id
                      AND revision.status = 'published'
                ) THEN
                    RAISE EXCEPTION 'current published revision must be a published revision of this scenario';
                END IF;

                IF NEW.current_draft_revision_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM ttx_scenario_revisions revision
                    WHERE revision.id = NEW.current_draft_revision_id
                      AND revision.scenario_template_id = NEW.id
                      AND revision.status = 'draft'
                ) THEN
                    RAISE EXCEPTION 'current draft revision must be a draft revision of this scenario';
                END IF;

                RETURN NEW;
            END
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER ttx_scenario_revision_pointers_valid
            BEFORE INSERT OR UPDATE OF current_published_revision_id, current_draft_revision_id
            ON ttx_scenario_templates
            FOR EACH ROW EXECUTE FUNCTION ttx_validate_scenario_revision_pointers()
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_protect_published_scenario_revision()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status = 'published' THEN
                    RAISE EXCEPTION 'published scenario revisions are immutable';
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER ttx_scenario_revisions_immutable
            BEFORE UPDATE OR DELETE ON ttx_scenario_revisions
            FOR EACH ROW EXECUTE FUNCTION ttx_protect_published_scenario_revision()
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ttx_protect_published_scenario_revision_inject()
            RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                parent_revision_id bigint;
            BEGIN
                parent_revision_id := CASE WHEN TG_OP = 'INSERT' THEN NEW.revision_id ELSE OLD.revision_id END;

                IF EXISTS (
                    SELECT 1 FROM ttx_scenario_revisions revision
                    WHERE revision.id = parent_revision_id AND revision.status = 'published'
                ) THEN
                    RAISE EXCEPTION 'injects of published scenario revisions are immutable';
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER ttx_scenario_revision_injects_immutable
            BEFORE INSERT OR UPDATE OR DELETE ON ttx_scenario_revision_injects
            FOR EACH ROW EXECUTE FUNCTION ttx_protect_published_scenario_revision_inject()
        SQL);
    }

    private function createPolicies(): void
    {
        DB::statement('ALTER TABLE ttx_scenario_revisions ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_scenario_revisions_select ON ttx_scenario_revisions FOR SELECT USING (
                (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin' AND actor.is_active AND actor.deleted_at IS NULL
                    )
                )
                OR (
                    NULLIF(current_setting('app.role', true), '') = 'tenant_admin'
                    AND EXISTS (
                        SELECT 1 FROM users actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::uuid
                          AND actor.role = 'tenant_admin' AND actor.is_active AND actor.deleted_at IS NULL
                    )
                    AND EXISTS (
                        SELECT 1 FROM ttx_scenario_templates template
                        WHERE template.id = scenario_template_id
                          AND template.status = 'published'
                          AND template.current_published_revision_id = ttx_scenario_revisions.id
                    )
                )
            )
        SQL);
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $command) {
            $using = $command === 'INSERT' ? '' : "USING (NULLIF(current_setting('app.role', true), '') = 'super_admin' AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.role = 'super_admin' AND actor.is_active AND actor.deleted_at IS NULL))";
            $check = $command === 'DELETE' ? '' : "WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin' AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.role = 'super_admin' AND actor.is_active AND actor.deleted_at IS NULL))";
            DB::statement('CREATE POLICY ttx_scenario_revisions_'.strtolower($command)." ON ttx_scenario_revisions FOR {$command} {$using} {$check}");
        }

        DB::statement('ALTER TABLE ttx_scenario_revision_injects ENABLE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY ttx_scenario_revision_injects_select ON ttx_scenario_revision_injects FOR SELECT USING (
                EXISTS (
                    SELECT 1 FROM ttx_scenario_revisions revision
                    WHERE revision.id = revision_id
                )
            )
        SQL);
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $command) {
            $using = $command === 'INSERT' ? '' : "USING (NULLIF(current_setting('app.role', true), '') = 'super_admin' AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.role = 'super_admin' AND actor.is_active AND actor.deleted_at IS NULL))";
            $check = $command === 'DELETE' ? '' : "WITH CHECK (NULLIF(current_setting('app.role', true), '') = 'super_admin' AND EXISTS (SELECT 1 FROM users actor WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint AND actor.role = 'super_admin' AND actor.is_active AND actor.deleted_at IS NULL))";
            DB::statement('CREATE POLICY ttx_scenario_revision_injects_'.strtolower($command)." ON ttx_scenario_revision_injects FOR {$command} {$using} {$check}");
        }
    }

    private function grantRuntimePrivileges(): void
    {
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON ttx_scenario_revisions TO awareness_app');
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON ttx_scenario_revision_injects TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE ttx_scenario_revisions_id_seq TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE ttx_scenario_revision_injects_id_seq TO awareness_app');
    }
};
