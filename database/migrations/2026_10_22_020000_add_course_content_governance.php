<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_versions', function (Blueprint $table) {
            $table->foreignId('content_owner_id')->nullable()->after('estimated_duration_minutes')->constrained('users')->restrictOnDelete();
            $table->date('last_reviewed_on')->nullable()->after('content_owner_id');
            $table->date('review_due_on')->nullable()->after('last_reviewed_on');
        });

        Schema::create('course_version_references', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_version_id')->constrained('course_versions')->cascadeOnDelete();
            $table->string('label', 500);
            $table->string('url', 2048)->nullable();
            $table->unsignedInteger('position');
            $table->timestampsTz();

            $table->unique(['course_version_id', 'position']);
            $table->index(['course_version_id', 'id']);
        });

        DB::statement("ALTER TABLE course_version_references ADD CONSTRAINT course_version_references_label_check CHECK (btrim(label) <> '' AND label = regexp_replace(label, '[[:cntrl:]]', '', 'g'))");
        DB::statement('ALTER TABLE course_version_references ADD CONSTRAINT course_version_references_position_check CHECK (position > 0)');
        DB::statement("ALTER TABLE course_version_references ADD CONSTRAINT course_version_references_url_check CHECK (url IS NULL OR url ~* '^https?://[^[:space:]]+$')");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.enforce_course_governance_metadata()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = pg_catalog
            AS $function$
            BEGIN
                IF NEW.content_owner_id IS NOT NULL AND (
                    TG_OP = 'INSERT'
                    OR OLD.content_owner_id IS DISTINCT FROM NEW.content_owner_id
                    OR (OLD.state = 'draft' AND NEW.state = 'published')
                ) AND NOT EXISTS (
                    SELECT 1 FROM public.users owner
                    WHERE owner.id = NEW.content_owner_id
                      AND owner.role = 'super_admin'
                      AND owner.tenant_id IS NULL
                      AND owner.is_active = true
                      AND owner.deleted_at IS NULL
                ) THEN
                    RAISE EXCEPTION 'Content Owner must be an active Platform Admin.' USING ERRCODE = '23514';
                END IF;

                IF NEW.last_reviewed_on IS NOT NULL AND NEW.last_reviewed_on > CURRENT_DATE THEN
                    RAISE EXCEPTION 'Last reviewed date cannot be in the future.' USING ERRCODE = '23514';
                END IF;
                IF NEW.last_reviewed_on IS NOT NULL AND NEW.review_due_on IS NOT NULL
                    AND NEW.review_due_on <= NEW.last_reviewed_on THEN
                    RAISE EXCEPTION 'Review due date must be after the last reviewed date.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER course_versions_governance_metadata BEFORE INSERT OR UPDATE ON course_versions FOR EACH ROW EXECUTE FUNCTION public.enforce_course_governance_metadata()');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.protect_course_version_reference_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY INVOKER
            SET search_path = pg_catalog
            AS $function$
            DECLARE target_version_id bigint;
            BEGIN
                target_version_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.course_version_id ELSE NEW.course_version_id END;

                IF NOT EXISTS (
                    SELECT 1 FROM public.course_versions version
                    WHERE version.id = target_version_id AND version.state = 'draft'
                ) THEN
                    RAISE EXCEPTION 'Governance references are mutable only for Draft Course Versions.' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'UPDATE' AND OLD.course_version_id IS DISTINCT FROM NEW.course_version_id THEN
                    RAISE EXCEPTION 'Governance references cannot move between Course Versions.' USING ERRCODE = '23514';
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $function$;
        SQL);
        DB::statement('CREATE TRIGGER course_version_references_draft_only BEFORE INSERT OR UPDATE OR DELETE ON course_version_references FOR EACH ROW EXECUTE FUNCTION public.protect_course_version_reference_mutation()');

        DB::statement('ALTER TABLE course_version_references ENABLE ROW LEVEL SECURITY');
        DB::statement('REVOKE ALL ON course_version_references FROM PUBLIC');
        DB::statement('REVOKE ALL ON SEQUENCE course_version_references_id_seq FROM PUBLIC');
        DB::statement(<<<'SQL'
            CREATE POLICY course_version_references_authorized_select ON course_version_references
            FOR SELECT USING (EXISTS (
                SELECT 1 FROM course_versions version WHERE version.id = course_version_id
            ))
        SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY course_version_references_platform_mutation ON course_version_references
            FOR ALL
            USING (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                )
            )
            WITH CHECK (
                NULLIF(current_setting('app.role', true), '') = 'super_admin'
                AND EXISTS (
                    SELECT 1 FROM users actor
                    WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                      AND actor.role = 'super_admin' AND actor.is_active = true AND actor.deleted_at IS NULL
                )
            )
        SQL);
        DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON course_version_references TO awareness_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE course_version_references_id_seq TO awareness_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('course_version_references');
        DB::statement('DROP FUNCTION IF EXISTS public.protect_course_version_reference_mutation()');
        DB::statement('DROP TRIGGER IF EXISTS course_versions_governance_metadata ON course_versions');
        DB::statement('DROP FUNCTION IF EXISTS public.enforce_course_governance_metadata()');

        Schema::table('course_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('content_owner_id');
            $table->dropColumn(['last_reviewed_on', 'review_due_on']);
        });
    }
};
