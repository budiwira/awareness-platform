<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('article_contents', function (Blueprint $table) {
            $table->foreignId('learning_item_id')->primary()->constrained('learning_items')->cascadeOnDelete();
            $table->longText('content_html');
            $table->timestamps();
        });

        Schema::create('media_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_version_id')->constrained('course_versions')->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('storage_disk', 100);
            $table->string('storage_key', 500);
            $table->string('mime_type', 255);
            $table->unsignedBigInteger('byte_size');
            $table->char('sha256', 64);
            $table->string('original_filename', 255)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['storage_disk', 'storage_key']);
        });

        Schema::create('video_contents', function (Blueprint $table) {
            $table->foreignId('learning_item_id')->primary()->constrained('learning_items')->cascadeOnDelete();
            $table->string('source_type', 20);
            $table->foreignId('media_asset_id')->nullable()->constrained('media_assets')->restrictOnDelete();
            $table->string('external_video_id', 255)->nullable();
            $table->unsignedInteger('duration_seconds');
            $table->foreignId('poster_media_asset_id')->nullable()->constrained('media_assets')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('video_caption_tracks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('video_learning_item_id');
            $table->string('language_code', 35);
            $table->string('label', 100);
            $table->string('source_type', 20);
            $table->foreignId('media_asset_id')->nullable()->constrained('media_assets')->restrictOnDelete();
            $table->string('provider_track_id', 255)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->foreign('video_learning_item_id')
                ->references('learning_item_id')->on('video_contents')->cascadeOnDelete();
            $table->unique(
                ['video_learning_item_id', 'language_code', 'label'],
                'video_caption_tracks_identity_unique',
            );
        });

        $this->addChecksAndIndexes();
        $this->addOwnershipTriggers();
        $this->addImmutabilityTriggers();
        $this->addRlsPolicies();
    }

    private function addChecksAndIndexes(): void
    {
        DB::statement("ALTER TABLE article_contents ADD CONSTRAINT article_contents_nonblank_check CHECK (btrim(content_html) <> '')");
        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_kind_check CHECK (kind IN ('image', 'video', 'caption', 'poster'))");
        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_disk_check CHECK (btrim(storage_disk) <> '')");
        DB::statement(<<<'SQL'
            ALTER TABLE media_assets
            ADD CONSTRAINT media_assets_storage_key_check
            CHECK (
                btrim(storage_key) <> ''
                AND storage_key !~ '(^/|(^|/)\.\.(/|$)|://)'
            )
        SQL);
        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_mime_check CHECK (btrim(mime_type) <> '')");
        DB::statement('ALTER TABLE media_assets ADD CONSTRAINT media_assets_byte_size_check CHECK (byte_size > 0)');
        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_sha256_check CHECK (sha256 ~ '^[0-9a-f]{64}$')");

        DB::statement("ALTER TABLE video_contents ADD CONSTRAINT video_contents_source_check CHECK (source_type IN ('private', 'youtube', 'vimeo'))");
        DB::statement('ALTER TABLE video_contents ADD CONSTRAINT video_contents_duration_check CHECK (duration_seconds > 0)');
        DB::statement(<<<'SQL'
            ALTER TABLE video_contents
            ADD CONSTRAINT video_contents_source_reference_check
            CHECK (
                (source_type = 'private' AND media_asset_id IS NOT NULL AND external_video_id IS NULL)
                OR
                (source_type = 'youtube' AND media_asset_id IS NULL
                    AND external_video_id IS NOT NULL
                    AND external_video_id ~ '^[A-Za-z0-9_-]{6,64}$')
                OR
                (source_type = 'vimeo' AND media_asset_id IS NULL
                    AND external_video_id IS NOT NULL
                    AND external_video_id ~ '^[0-9]{1,20}$')
            )
        SQL);

        DB::statement("ALTER TABLE video_caption_tracks ADD CONSTRAINT video_caption_tracks_language_check CHECK (language_code ~ '^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$')");
        DB::statement("ALTER TABLE video_caption_tracks ADD CONSTRAINT video_caption_tracks_label_check CHECK (btrim(label) <> '')");
        DB::statement("ALTER TABLE video_caption_tracks ADD CONSTRAINT video_caption_tracks_source_check CHECK (source_type IN ('uploaded', 'provider'))");
        DB::statement(<<<'SQL'
            ALTER TABLE video_caption_tracks
            ADD CONSTRAINT video_caption_tracks_source_reference_check
            CHECK (
                (source_type = 'uploaded' AND media_asset_id IS NOT NULL AND provider_track_id IS NULL)
                OR
                (source_type = 'provider' AND media_asset_id IS NULL
                    AND provider_track_id IS NOT NULL AND btrim(provider_track_id) <> '')
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX video_caption_tracks_one_default
            ON video_caption_tracks (video_learning_item_id)
            WHERE is_default = true
        SQL);
    }

    private function addOwnershipTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_article_media_ownership()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                item_version_id bigint;
                referenced_asset_id bigint;
            BEGIN
                SELECT module.course_version_id INTO item_version_id
                FROM learning_items AS item
                JOIN course_modules AS module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id;

                FOR referenced_asset_id IN
                    SELECT captures[1]::bigint
                    FROM regexp_matches(
                        NEW.content_html,
                        'src\s*=\s*["'']\/course-media\/([1-9][0-9]*)["'']',
                        'g'
                    ) AS captures
                LOOP
                    IF NOT EXISTS (
                        SELECT 1 FROM media_assets
                        WHERE id = referenced_asset_id
                          AND course_version_id = item_version_id
                          AND kind = 'image'
                    ) THEN
                        RAISE EXCEPTION 'Article media must be an image owned by the same course version.' USING ERRCODE = '23514';
                    END IF;
                END LOOP;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER article_contents_media_ownership
            BEFORE INSERT OR UPDATE ON article_contents
            FOR EACH ROW EXECUTE FUNCTION enforce_course_article_media_ownership()
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_video_media_ownership()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                item_version_id bigint;
            BEGIN
                SELECT module.course_version_id INTO item_version_id
                FROM learning_items AS item
                JOIN course_modules AS module ON module.id = item.course_module_id
                WHERE item.id = NEW.learning_item_id;

                IF NEW.media_asset_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM media_assets
                    WHERE id = NEW.media_asset_id
                      AND course_version_id = item_version_id
                      AND kind = 'video'
                ) THEN
                    RAISE EXCEPTION 'Private video asset must be a video owned by the same course version.' USING ERRCODE = '23514';
                END IF;

                IF NEW.poster_media_asset_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM media_assets
                    WHERE id = NEW.poster_media_asset_id
                      AND course_version_id = item_version_id
                      AND kind IN ('poster', 'image')
                ) THEN
                    RAISE EXCEPTION 'Poster asset must be an image or poster owned by the same course version.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER video_contents_media_ownership
            BEFORE INSERT OR UPDATE ON video_contents
            FOR EACH ROW EXECUTE FUNCTION enforce_course_video_media_ownership()
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_course_caption_media_ownership()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                item_version_id bigint;
            BEGIN
                SELECT module.course_version_id INTO item_version_id
                FROM learning_items AS item
                JOIN course_modules AS module ON module.id = item.course_module_id
                WHERE item.id = NEW.video_learning_item_id;

                IF NEW.media_asset_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM media_assets
                    WHERE id = NEW.media_asset_id
                      AND course_version_id = item_version_id
                      AND kind = 'caption'
                ) THEN
                    RAISE EXCEPTION 'Uploaded caption asset must be a caption owned by the same course version.' USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $$
        SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER video_caption_tracks_media_ownership
            BEFORE INSERT OR UPDATE ON video_caption_tracks
            FOR EACH ROW EXECUTE FUNCTION enforce_course_caption_media_ownership()
        SQL);
    }

    private function addImmutabilityTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_published_course_content_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                old_version_id bigint;
                new_version_id bigint;
                version_state varchar(20);
            BEGIN
                IF TG_TABLE_NAME = 'media_assets' THEN
                    IF TG_OP = 'UPDATE'
                        AND OLD.course_version_id IS DISTINCT FROM NEW.course_version_id THEN
                        RAISE EXCEPTION 'Media Assets cannot be moved between Course Versions.' USING ERRCODE = '23514';
                    END IF;

                    IF TG_OP IN ('UPDATE', 'DELETE') THEN
                        old_version_id := OLD.course_version_id;
                    END IF;
                    IF TG_OP IN ('INSERT', 'UPDATE') THEN
                        new_version_id := NEW.course_version_id;
                    END IF;
                ELSIF TG_TABLE_NAME = 'video_caption_tracks' THEN
                    IF TG_OP IN ('UPDATE', 'DELETE') THEN
                        SELECT module.course_version_id INTO old_version_id
                        FROM learning_items AS item
                        JOIN course_modules AS module ON module.id = item.course_module_id
                        WHERE item.id = OLD.video_learning_item_id;
                    END IF;
                    IF TG_OP IN ('INSERT', 'UPDATE') THEN
                        SELECT module.course_version_id INTO new_version_id
                        FROM learning_items AS item
                        JOIN course_modules AS module ON module.id = item.course_module_id
                        WHERE item.id = NEW.video_learning_item_id;
                    END IF;
                ELSE
                    IF TG_OP IN ('UPDATE', 'DELETE') THEN
                        SELECT module.course_version_id INTO old_version_id
                        FROM learning_items AS item
                        JOIN course_modules AS module ON module.id = item.course_module_id
                        WHERE item.id = OLD.learning_item_id;
                    END IF;
                    IF TG_OP IN ('INSERT', 'UPDATE') THEN
                        SELECT module.course_version_id INTO new_version_id
                        FROM learning_items AS item
                        JOIN course_modules AS module ON module.id = item.course_module_id
                        WHERE item.id = NEW.learning_item_id;
                    END IF;
                END IF;

                IF old_version_id IS NOT NULL THEN
                    SELECT state INTO version_state FROM course_versions WHERE id = old_version_id;
                    IF version_state = 'published' THEN
                        RAISE EXCEPTION 'Published course content is immutable.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                IF new_version_id IS NOT NULL THEN
                    SELECT state INTO version_state FROM course_versions WHERE id = new_version_id;
                    IF version_state = 'published' THEN
                        RAISE EXCEPTION 'Content cannot be added to or moved into a published course version.' USING ERRCODE = '23514';
                    END IF;
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$
        SQL);

        foreach (['article_contents', 'media_assets', 'video_contents', 'video_caption_tracks'] as $table) {
            DB::statement(<<<SQL
                CREATE TRIGGER {$table}_published_parent_immutable
                BEFORE INSERT OR UPDATE OR DELETE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION prevent_published_course_content_mutation()
            SQL);
        }
    }

    private function addRlsPolicies(): void
    {
        foreach (['article_contents', 'media_assets', 'video_contents', 'video_caption_tracks'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement(<<<SQL
                CREATE POLICY {$table}_platform_authoring ON {$table}
                FOR ALL
                USING (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users AS actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin'
                          AND actor.is_active = true
                          AND actor.deleted_at IS NULL
                    )
                )
                WITH CHECK (
                    NULLIF(current_setting('app.role', true), '') = 'super_admin'
                    AND EXISTS (
                        SELECT 1 FROM users AS actor
                        WHERE actor.id = NULLIF(current_setting('app.user_id', true), '')::bigint
                          AND actor.role = 'super_admin'
                          AND actor.is_active = true
                          AND actor.deleted_at IS NULL
                    )
                )
            SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('video_caption_tracks');
        Schema::dropIfExists('video_contents');
        Schema::dropIfExists('article_contents');
        Schema::dropIfExists('media_assets');

        DB::statement('DROP FUNCTION IF EXISTS prevent_published_course_content_mutation()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_caption_media_ownership()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_video_media_ownership()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_course_article_media_ownership()');
    }
};
