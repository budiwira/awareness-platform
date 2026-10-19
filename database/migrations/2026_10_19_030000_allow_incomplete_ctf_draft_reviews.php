<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE ctf_challenge_version_reviews ALTER COLUMN solution_explanation_html DROP NOT NULL');
        DB::statement('ALTER TABLE ctf_challenge_version_reviews ALTER COLUMN security_concept_html DROP NOT NULL');
        DB::statement('ALTER TABLE ctf_challenge_version_reviews ALTER COLUMN remediation_html DROP NOT NULL');

        DB::statement('ALTER TABLE ctf_challenge_version_reviews DROP CONSTRAINT ctf_version_reviews_solution_check');
        DB::statement('ALTER TABLE ctf_challenge_version_reviews DROP CONSTRAINT ctf_version_reviews_concept_check');
        DB::statement('ALTER TABLE ctf_challenge_version_reviews DROP CONSTRAINT ctf_version_reviews_remediation_check');
        DB::statement("ALTER TABLE ctf_challenge_version_reviews ADD CONSTRAINT ctf_version_reviews_solution_check CHECK (solution_explanation_html IS NULL OR btrim(solution_explanation_html) <> '')");
        DB::statement("ALTER TABLE ctf_challenge_version_reviews ADD CONSTRAINT ctf_version_reviews_concept_check CHECK (security_concept_html IS NULL OR btrim(security_concept_html) <> '')");
        DB::statement("ALTER TABLE ctf_challenge_version_reviews ADD CONSTRAINT ctf_version_reviews_remediation_check CHECK (remediation_html IS NULL OR btrim(remediation_html) <> '')");
    }

    public function down(): void
    {
        $incompleteDrafts = DB::table('ctf_challenge_version_reviews as review')
            ->join('ctf_challenge_versions as version', 'version.id', '=', 'review.challenge_version_id')
            ->where('version.state', 'draft')
            ->where(function ($query): void {
                $query->whereNull('review.solution_explanation_html')
                    ->orWhereNull('review.security_concept_html')
                    ->orWhereNull('review.remediation_html');
            })
            ->exists();

        if ($incompleteDrafts) {
            throw new LogicException('Cannot roll back while incomplete CTF Draft reviews exist.');
        }

        DB::statement('ALTER TABLE ctf_challenge_version_reviews DROP CONSTRAINT ctf_version_reviews_solution_check');
        DB::statement('ALTER TABLE ctf_challenge_version_reviews DROP CONSTRAINT ctf_version_reviews_concept_check');
        DB::statement('ALTER TABLE ctf_challenge_version_reviews DROP CONSTRAINT ctf_version_reviews_remediation_check');
        DB::statement("ALTER TABLE ctf_challenge_version_reviews ADD CONSTRAINT ctf_version_reviews_solution_check CHECK (btrim(solution_explanation_html) <> '')");
        DB::statement("ALTER TABLE ctf_challenge_version_reviews ADD CONSTRAINT ctf_version_reviews_concept_check CHECK (btrim(security_concept_html) <> '')");
        DB::statement("ALTER TABLE ctf_challenge_version_reviews ADD CONSTRAINT ctf_version_reviews_remediation_check CHECK (btrim(remediation_html) <> '')");

        DB::statement('ALTER TABLE ctf_challenge_version_reviews ALTER COLUMN solution_explanation_html SET NOT NULL');
        DB::statement('ALTER TABLE ctf_challenge_version_reviews ALTER COLUMN security_concept_html SET NOT NULL');
        DB::statement('ALTER TABLE ctf_challenge_version_reviews ALTER COLUMN remediation_html SET NOT NULL');
    }
};
