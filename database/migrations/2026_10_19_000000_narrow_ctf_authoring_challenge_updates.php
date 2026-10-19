<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('REVOKE UPDATE ON ctf_challenges FROM awareness_ctf_authoring');
        DB::statement(<<<'SQL'
            GRANT UPDATE (
                title,
                description,
                category,
                difficulty,
                points,
                hint,
                is_active,
                status,
                lifecycle_state,
                current_published_version_id,
                archived_by,
                archived_at,
                updated_at
            ) ON ctf_challenges TO awareness_ctf_authoring
        SQL);
    }

    public function down(): void
    {
        DB::statement('GRANT UPDATE ON ctf_challenges TO awareness_ctf_authoring');
    }
};
